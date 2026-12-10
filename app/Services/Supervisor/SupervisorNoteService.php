<?php

namespace App\Services\Supervisor;

use App\Exceptions\Supervisor\NotInTeamException;
use App\Models\SupervisorTechnicianNote;
use App\Models\User;

/**
 * Private supervisor notes about a technician.
 * Visibility (approved): the author, Support and super_admin. Other supervisors never see them — not even
 * after the technician moves to their team. Only the author can edit or delete a note, and only while the
 * technician is in their team.
 */
class SupervisorNoteService
{
    public function __construct(private readonly SupervisorScope $scope, private readonly SupervisorAudit $audit) {}

    public function list(User $supervisor, int $technicianId): array
    {
        $technician = $this->scope->technicianOrFail($supervisor, $technicianId);

        return SupervisorTechnicianNote::where('technician_id', $technician->id)
            ->where('author_id', $supervisor->id)
            ->latest('id')->get(['id', 'technician_id', 'body', 'created_at', 'updated_at'])->all();
    }

    public function create(User $supervisor, int $technicianId, string $body): SupervisorTechnicianNote
    {
        $technician = $this->scope->technicianOrFail($supervisor, $technicianId);

        $note = SupervisorTechnicianNote::create(['technician_id' => $technician->id, 'author_id' => $supervisor->id, 'body' => $body]);

        $this->audit->record($supervisor, 'add_note', 'Supervisor added a technician note', 'إضافة ملاحظة على فني', ['technician_id' => $technician->id, 'note_id' => $note->id]);

        return $note;
    }

    public function update(User $supervisor, int $technicianId, int $noteId, string $body): SupervisorTechnicianNote
    {
        $note = $this->ownNote($supervisor, $technicianId, $noteId);
        $note->update(['body' => $body]);

        $this->audit->record($supervisor, 'update_note', 'Supervisor edited a technician note', 'تعديل ملاحظة على فني', ['technician_id' => $technicianId, 'note_id' => $note->id]);

        return $note;
    }

    public function delete(User $supervisor, int $technicianId, int $noteId): void
    {
        $note = $this->ownNote($supervisor, $technicianId, $noteId);
        $note->delete();

        $this->audit->record($supervisor, 'delete_note', 'Supervisor deleted a technician note', 'حذف ملاحظة على فني', ['technician_id' => $technicianId, 'note_id' => $noteId]);
    }

    /** Support / super_admin: every supervisor's notes on a technician. */
    public static function allForTechnician(int $technicianId): array
    {
        return SupervisorTechnicianNote::with('author:id,username')
            ->where('technician_id', $technicianId)
            ->latest('id')->get()
            ->map(fn($n) => [
                'id' => $n->id, 'body' => $n->body, 'author' => $n->author?->only(['id', 'username']),
                'created_at' => $n->created_at?->toDateTimeString(), 'updated_at' => $n->updated_at?->toDateTimeString(),
            ])->all();
    }

    private function ownNote(User $supervisor, int $technicianId, int $noteId): SupervisorTechnicianNote
    {
        $technician = $this->scope->technicianOrFail($supervisor, $technicianId);

        return SupervisorTechnicianNote::where('technician_id', $technician->id)
            ->where('author_id', $supervisor->id)
            ->whereKey($noteId)
            ->first() ?? throw new NotInTeamException('Note');
    }
}
