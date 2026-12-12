"""One synthetic Pusher handshake via the local fixture Nginx. No third-party modules."""
import base64
import json
import os
import socket
import ssl
import struct
import sys
from contextlib import ExitStack

origin, expected, *certificate = sys.argv[1:]
with ExitStack() as stack:
    sock = stack.enter_context(socket.create_connection(("127.0.0.1", 18083 if certificate else 18080), timeout=5))
    if certificate:
        context = ssl.create_default_context(cafile=certificate[0])
        sock = stack.enter_context(context.wrap_socket(sock, server_hostname="localhost"))
    key = base64.b64encode(os.urandom(16)).decode()
    request = (
        "GET /app/fixture?protocol=7&client=js&version=8 HTTP/1.1\r\n"
        "Host: localhost\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
        f"Origin: https://{origin}\r\nSec-WebSocket-Key: {key}\r\n"
        "Sec-WebSocket-Version: 13\r\n\r\n"
    )
    sock.sendall(request.encode())
    stream = stack.enter_context(sock.makefile("rb"))
    assert stream.readline().startswith(b"HTTP/1.1 101 ")
    while stream.readline() not in (b"\r\n", b""):
        pass
    opcode, length = stream.read(2)
    assert opcode & 15 == 1
    if length == 126:
        length = struct.unpack("!H", stream.read(2))[0]
    message = json.loads(stream.read(length))
    assert message["event"] == {
        "established": "pusher:connection_established",
        "disconnected": "pusher:connection_established",
        "refused": "pusher:error",
    }[expected]
    if expected == "disconnected":
        print("connected", flush=True)
        sock.settimeout(30)
        header = stream.read(2)
        assert not header or header[0] & 15 == 8, "Expected Reverb shutdown to close the active socket"
