"""Retire only an explicitly reviewed cohort of 17 never-run legacy broadcasts."""

import argparse
import hashlib
import json
import os
from pathlib import Path
import re
import subprocess
import sys


COUNT = 17
FIELDS = 'id,queue,payload,attempts,reserved_at,available_at,created_at'
IDENTITY = "SELECT CONCAT(@@server_uuid,':',HEX(DATABASE()))"
PROJECTION = 'id,HEX(queue),HEX(payload),attempts,reserved_at,available_at,created_at'
ENVELOPE = "IF(JSON_VALID(payload),payload,'{}')"
EVENT = r'App\Events\SurveySubmitted'
WRAPPER = r'Illuminate\Broadcasting\BroadcastEvent'
TYPE = (f"BINARY JSON_UNQUOTE(JSON_EXTRACT({ENVELOPE},'$.displayName'))=0x{EVENT.encode().hex()} AND "
        f"BINARY JSON_UNQUOTE(JSON_EXTRACT({ENVELOPE},'$.data.commandName'))=0x{WRAPPER.encode().hex()}")
SUMMARY = ('id,HEX(queue),LOWER(SHA2(CAST(payload AS BINARY),256)),attempts,reserved_at,available_at,created_at,'
           f'IF({TYPE},1,0)')


def digest(data):
    return hashlib.sha256(data).hexdigest()


def encode(data):
    return (json.dumps(data, sort_keys=True, separators=(',', ':')) + '\n').encode()


def run(command, data=None):
    result = subprocess.run(command, input=data, capture_output=True)
    if result.returncode:
        raise ValueError('Command refused; reconcile the exact IDs before retrying.')
    return result.stdout


def mysql(client_file):
    if (client_file.is_symlink() or not client_file.is_file() or client_file.stat().st_mode & 0o077
            or client_file.stat().st_uid != os.getuid()):
        raise ValueError('Use a private owner-only MySQL options file.')
    command = ['mysql', '--defaults-file=' + str(client_file.resolve()), '--skip-force', '--skip-reconnect',
               '--binary-mode', '--batch', '--raw', '--skip-column-names']
    return lambda sql: run(command, sql.encode()).decode('ascii').splitlines()


def read_rows(client, projection, where):
    identity, version, *rows = client(f'START TRANSACTION READ ONLY; {IDENTITY}; SELECT VERSION(); '
                                     f'SELECT {projection} FROM jobs WHERE {where} ORDER BY id; COMMIT;')
    if not re.fullmatch(r'[a-f0-9-]{36}:[A-F0-9]+', identity) or not re.fullmatch(r'8\.0\.46(?:-[^\s]+)?', version):
        raise ValueError('Unexpected MySQL identity.')
    return identity, [row.split('\t') for row in rows]


def validate(rows, cutoff):
    if len(rows) != COUNT:
        raise ValueError('Cohort size differs from 17.')
    ids = []
    for ident, queue, fingerprint, attempts, reserved, available, created, match in rows:
        if (not re.fullmatch('[1-9][0-9]*', ident) or queue != '64656661756C74' or attempts != '0' or reserved != 'NULL'
                or not available.isdecimal() or not created.isdecimal() or int(created) >= cutoff
                or not re.fullmatch('[a-f0-9]{64}', fingerprint) or match != '1'):
            raise ValueError('A row is outside the approved inactive broadcast cohort.')
        ids.append(int(ident))
    if ids != sorted(set(ids)):
        raise ValueError('Unexpected ID order or duplicates.')
    return ','.join(map(str, ids))


def summarize(rows):
    summaries = []
    for ident, queue, payload, attempts, reserved, available, created in rows:
        raw = bytes.fromhex(payload)
        envelope = json.loads(raw)
        matches = envelope.get('displayName') == EVENT and envelope.get('data', {}).get('commandName') == WRAPPER
        summaries.append([ident, queue, digest(raw), attempts, reserved, available, created, '1' if matches else '0'])
    return summaries


def read_manifest(path, approved):
    private = path.read_bytes()
    if digest(private) != approved:
        raise ValueError('Approved manifest digest differs.')
    manifest = json.loads(private)
    return manifest, validate(manifest['rows'], int(manifest['cutoff']))


def from_restic(snapshot):
    if not re.fullmatch('[0-9a-f]{64}', snapshot):
        raise ValueError('Use the full Restic snapshot ID.')
    return run(['restic', 'dump', snapshot, '/historical-broadcasts.json'])


def guard(expression):
    # MySQL aborts a non-interactive batch on a multi-row scalar subquery. Closing
    # the connection rolls back the InnoDB transaction if COMMIT was not reached.
    return f'SELECT IF(({expression}),1,(SELECT n FROM (SELECT 1 n UNION ALL SELECT 2) abort_batch));'


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('client', type=Path)
    parser.add_argument('manifest', type=Path)
    commands = parser.add_subparsers(dest='action', required=True)
    preview = commands.add_parser('dry-run')
    preview.add_argument('cutoff_utc_epoch', type=int)
    for name in ('archive', 'retire', 'restore'):
        stage = commands.add_parser(name)
        stage.add_argument('approved_sha256')
        if name != 'archive':
            stage.add_argument('snapshot')
    args = parser.parse_args()
    os.umask(0o077)
    client = mysql(args.client)

    if args.action == 'dry-run':
        cutoff = args.cutoff_utc_epoch
        if cutoff <= 0:
            raise ValueError('Enter the separately verified UTC cutoff.')
        identity, rows = read_rows(client, SUMMARY, f"BINARY queue=BINARY 'default' AND created_at<{cutoff}")
        validate(rows, cutoff)
        data = encode({'identity': identity, 'cutoff': cutoff, 'event': EVENT, 'wrapper': WRAPPER, 'rows': rows})
        with args.manifest.open('xb') as output:
            output.write(data)
        print(f'Dry run matched {COUNT} IDs. manifest_sha256={digest(data)}')
        return

    manifest, ids = read_manifest(args.manifest, args.approved_sha256)
    if args.action == 'archive':
        identity, rows = read_rows(client, PROJECTION, f'id IN ({ids})')
        if identity != manifest['identity'] or summarize(rows) != manifest['rows']:
            raise ValueError('Exact cohort no longer matches the manifest.')
        image = encode({'manifest_sha256': args.approved_sha256, 'rows': rows})
        result = run(['restic', 'backup', '--stdin', '--stdin-filename', 'historical-broadcasts.json',
                      '--tag', 'medsurvey-historical-broadcasts', '--json'], image)
        record = next(record for record in map(json.loads, result.splitlines()) if record.get('message_type') == 'summary')
        snapshot = record['snapshot_id']
        if not re.fullmatch('[0-9a-f]{8,64}', snapshot):
            raise ValueError('Unexpected Restic snapshot ID.')
        # Restic backup may return an abbreviated ID. Resolve to a single full ID.
        snapshots = json.loads(run(['restic', 'snapshots', '--json', snapshot]))
        if len(snapshots) != 1 or from_restic(snapshots[0]['id']) != image:
            raise ValueError('Could not restore the exact encrypted row archive.')
        print(f"Verified snapshot={snapshots[0]['id']} archive_sha256={digest(image)}")
        return

    archived = json.loads(from_restic(args.snapshot))
    rows = archived['rows']
    if archived['manifest_sha256'] != args.approved_sha256 or summarize(rows) != manifest['rows']:
        raise ValueError('Restored row image differs from the approved manifest.')
    identity = manifest['identity']
    if not re.fullmatch(r'[a-f0-9-]{36}:[A-F0-9]+', identity):
        raise ValueError('Invalid source database identity.')
    batch = ['SET SESSION innodb_lock_wait_timeout=10;', 'START TRANSACTION;', guard(f"({IDENTITY})='{identity}'"),
             guard("(SELECT engine FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='jobs')='InnoDB'"),
             guard('(SELECT GROUP_CONCAT(column_name ORDER BY ordinal_position) FROM information_schema.columns '
                   f"WHERE table_schema=DATABASE() AND table_name='jobs')='{FIELDS}'"),
             f'SELECT id FROM jobs WHERE id IN ({ids}) ORDER BY id FOR UPDATE;']
    if args.action == 'retire':
        exact = ' OR '.join(f"(id={row[0]} AND LOWER(SHA2(CAST(payload AS BINARY),256))='{row[2]}' "
                            f'AND available_at={row[5]} AND created_at={row[6]})' for row in manifest['rows'])
        batch.append(f"DELETE FROM jobs WHERE BINARY queue=BINARY 'default' AND attempts=0 "
                     f'AND reserved_at IS NULL AND ({TYPE}) AND ({exact});')
    else:
        values = ','.join(f'({i},0x{q},0x{p},{a},NULL,{v},{c})' for i, q, p, a, _, v, c in rows)
        batch.append(f'INSERT INTO jobs ({FIELDS}) VALUES {values};')
    batch.extend(['SET @affected=ROW_COUNT();', guard(f'@affected={COUNT}'), 'COMMIT;', "SELECT 'DONE';"])
    if client('\n'.join(batch))[-1:] != ['DONE']:
        raise ValueError('Commit outcome unknown; reconcile all 17 exact IDs.')
    print(f'{args.action} committed for {COUNT} approved IDs.')


if __name__ == '__main__':
    try:
        main()
    except (OSError, ValueError, KeyError, TypeError, StopIteration) as error:
        sys.exit(f'Stopped ({type(error).__name__}). Verify private inputs and the exact cohort.')
