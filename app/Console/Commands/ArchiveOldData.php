<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\SurveyResponse;
use App\Models\Ticket;
use App\Support\DashboardUpdates;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ArchiveOldData extends Command
{
    protected $signature = 'archive:old-data {--years=3 : Archive records older than this number of years}';

    protected $description = 'Archive survey responses, related tickets, and audit logs older than the configured retention period';

    public function handle(): int
    {
        $years = max(1, (int) $this->option('years'));
        $cutoff = now()->subYears($years);
        $archivedResponses = 0;
        $archivedTickets = 0;
        $archivedAuditLogs = 0;
        $archivedTicketsHasTenantId = Schema::hasColumn('archived_tickets', 'tenantId');
        $archivedAuditLogsHasTenantId = Schema::hasColumn('archived_audit_logs', 'tenantId');

        SurveyResponse::query()
            ->where('submittedAt', '<', $cutoff)
            ->orderBy('id')
            ->chunkById(500, function ($responses) use (&$archivedResponses, &$archivedTickets, $archivedTicketsHasTenantId): void {
                DB::transaction(function () use ($responses, &$archivedResponses, &$archivedTickets, $archivedTicketsHasTenantId): void {
                    $responseIds = $responses->pluck('id');
                    $tickets = Ticket::query()
                        ->whereIn('responseId', $responseIds)
                        ->get();

                    if ($tickets->isNotEmpty()) {
                        $ticketRows = $tickets->map(function (Ticket $ticket) use ($archivedTicketsHasTenantId): array {
                            $row = [
                                'id' => $ticket->id,
                                'responseId' => $ticket->responseId,
                                'department' => $ticket->department,
                                'patientName' => $ticket->patientName,
                                'patientPhone' => $ticket->patientPhone,
                                'priority' => $ticket->priority,
                                'status' => $ticket->status,
                                'description' => $ticket->description,
                                'createdAt' => $ticket->createdAt,
                                'resolvedAt' => $ticket->resolvedAt,
                                'resolutionNotes' => $ticket->resolutionNotes,
                                'assignedTo' => $ticket->assignedTo,
                                'archivedAt' => now(),
                            ];

                            if ($archivedTicketsHasTenantId) {
                                $row['tenantId'] = $ticket->tenantId;
                            }

                            return $row;
                        })->all();

                        DB::table('archived_tickets')->insertOrIgnore($ticketRows);
                        Ticket::query()->whereIn('id', $tickets->pluck('id'))->delete();
                        $archivedTickets += count($ticketRows);
                    }

                    $rows = $responses->map(fn (SurveyResponse $response) => [
                        'id' => $response->id,
                        'surveyId' => $response->surveyId,
                        'tenantId' => $response->tenantId,
                        'answers' => json_encode($response->answers ?? []),
                        'patientName' => $response->patientName,
                        'patientPhone' => $response->patientPhone,
                        'ageGroup' => $response->ageGroup,
                        'gender' => $response->gender,
                        'visitType' => $response->visitType,
                        'department' => $response->department,
                        'overallScore' => $response->overallScore,
                        'submittedAt' => $response->submittedAt,
                        'archivedAt' => now(),
                    ])->all();

                    DB::table('archived_survey_responses')->insertOrIgnore($rows);
                    SurveyResponse::query()->whereIn('id', $responseIds)->delete();
                    $scopes = $responses->concat($tickets)
                        ->map(fn ($row) => [$row->tenantId, $row->department])->unique()->all();
                    DB::afterCommit(function () use ($scopes): void {
                        foreach ($scopes as [$tenant, $department]) {
                            DashboardUpdates::changed($tenant, $department);
                        }
                    });
                    $archivedResponses += count($rows);
                });
            }, 'id');

        AuditLog::query()
            ->where('timestamp', '<', $cutoff)
            ->orderBy('id')
            ->chunkById(500, function ($logs) use (&$archivedAuditLogs, $archivedAuditLogsHasTenantId): void {
                DB::transaction(function () use ($logs, &$archivedAuditLogs, $archivedAuditLogsHasTenantId): void {
                    $rows = $logs->map(function (AuditLog $log) use ($archivedAuditLogsHasTenantId): array {
                        $row = [
                            'id' => $log->id,
                            'userId' => $log->userId,
                            'action' => $log->action,
                            'details' => $log->details,
                            'ipAddress' => $log->ipAddress,
                            'userAgent' => $log->userAgent,
                            'deviceName' => $log->deviceName,
                            'timestamp' => $log->timestamp,
                            'archivedAt' => now(),
                        ];

                        if ($archivedAuditLogsHasTenantId) {
                            $row['tenantId'] = $log->tenantId;
                        }

                        return $row;
                    })->all();

                    DB::table('archived_audit_logs')->insertOrIgnore($rows);
                    AuditLog::query()->whereIn('id', $logs->pluck('id'))->delete();
                    $archivedAuditLogs += count($rows);
                });
            }, 'id');

        $this->info("Archived {$archivedResponses} survey response(s), {$archivedTickets} ticket(s), and {$archivedAuditLogs} audit log(s).");

        return self::SUCCESS;
    }
}
