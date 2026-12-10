<?php

namespace App\Services;

use App\Models\Ticket;
use App\Support\Privacy;
use App\Traits\ResolvesAuditTarget;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;

class TicketService
{
    use ResolvesAuditTarget;

    public function index(Request $request): Collection
    {
        $user = auth('api')->user();

        return Ticket::query()
            ->with('response')
            ->forUserAccess($user)
            ->when($request->query('status'), fn ($query) => $query->where('status', $request->query('status')))
            ->when($request->query('department') && $user?->role !== 'head_of_department', fn ($query) => $query->where('department', $request->query('department')))
            ->orderByDesc('createdAt')
            ->take(200)
            ->get();
    }

    public function update(string $id, array $payload, $user): Ticket
    {
        $ticket = $this->resolveAuditTarget(request(), 'audit_pre_target_ticket', fn () => Ticket::query()->with('response')->find($id));

        if (! $ticket || ! $this->belongsToUserTenant($ticket, $user)) {
            throw new \RuntimeException('Ticket not found');
        }

        if ($user?->role === 'unit_manager') {
            throw new \RuntimeException('Forbidden');
        }

        if (($user?->role === 'head_of_department' && ! $user->restrictedDepartment()) || ($user?->restrictedDepartment() && $ticket->department !== $user->restrictedDepartment())) {
            throw new \RuntimeException('Forbidden');
        }

        $update = [];
        foreach (['status', 'resolutionNotes', 'assignedTo'] as $field) {
            if (array_key_exists($field, $payload)) {
                $update[$field] = $payload[$field];
            }
        }

        if (($payload['status'] ?? null) === 'resolved') {
            $update['resolvedAt'] = now();
        }

        $ticket->update($update);

        return $ticket->fresh();
    }

    public function destroy(string $id, $user): void
    {
        $ticket = $this->resolveAuditTarget(request(), 'audit_pre_target_ticket', fn () => Ticket::query()->with('response')->find($id));

        if (! $ticket || ! $this->belongsToUserTenant($ticket, $user)) {
            throw new \RuntimeException('Ticket not found');
        }

        if (($user?->role === 'head_of_department' && ! $user->restrictedDepartment()) || ($user?->restrictedDepartment() && $ticket->department !== $user->restrictedDepartment())) {
            throw new \RuntimeException('Forbidden');
        }

        $ticket->delete();
    }

    public function transformTicket(Ticket $ticket): array
    {
        return [
            'id' => $ticket->id,
            'responseId' => $ticket->responseId,
            'department' => $ticket->department,
            'patientName' => $ticket->patientName,
            'patientPhone' => request()->user()?->can('responses.view-contact') ? $ticket->patientPhone : Privacy::maskPhone($ticket->patientPhone),
            'priority' => $ticket->priority,
            'status' => $ticket->status,
            'description' => $ticket->description,
            'createdAt' => optional($ticket->createdAt)->toISOString(),
            'resolvedAt' => optional($ticket->resolvedAt)->toISOString(),
            'resolutionNotes' => $ticket->resolutionNotes,
            'assignedTo' => $ticket->assignedTo,
        ];
    }

    private function belongsToUserTenant(Ticket $ticket, $user): bool
    {
        if (! $user?->tenantId) {
            return true;
        }

        return $ticket->tenantId === $user->tenantId
            || ($ticket->tenantId === null && $ticket->response?->tenantId === $user->tenantId);
    }
}
