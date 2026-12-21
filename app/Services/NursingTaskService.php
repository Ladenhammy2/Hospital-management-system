<?php

namespace App\Services;

use App\Models\NursingTask;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** B4.5 — the nursing task board. Tasks hang off open visits and
 *  run pending → done | skipped through the D-9 map; terminal rows
 *  stay for the record (D-7). Every write audits under B4.5. */
class NursingTaskService
{
    /** Add a task to an open visit — a closed visit takes no new work. */
    public function add(Visit $visit, User $actor, string $task, ?string $dueAt = null, string $pageKey = 'B4.5'): NursingTask
    {
        if (! $visit->isOpen()) {
            throw ValidationException::withMessages([
                'visit' => "Tasks can't be added — {$visit->visit_number} is "
                    .str_replace('_', ' ', $visit->status).'.',
            ]);
        }

        return DB::transaction(function () use ($visit, $actor, $task, $dueAt, $pageKey) {
            $entry = NursingTask::create([
                'visit_id' => $visit->id,
                'task' => trim($task),
                'due_at' => $dueAt ?: null,
                'status' => 'pending',
            ]);

            AuditLogger::record('create', $entry,
                new: [
                    'visit_number' => $visit->visit_number,
                    'task' => $entry->task,
                    'due_at' => $entry->due_at?->toDateTimeString(),
                ],
                module: 'visits', pageKey: $pageKey,
                reason: "Task added on {$visit->visit_number}");

            return $entry;
        });
    }

    /** pending → done | skipped, stamping who/when and the note. */
    public function transition(NursingTask $task, string $to, User $actor, ?string $note = null, string $pageKey = 'B4.5'): NursingTask
    {
        if (! $task->canTransitionTo($to)) {
            throw ValidationException::withMessages([
                'task' => "This task is already {$task->status} — it can't be marked {$to}.",
            ]);
        }

        return DB::transaction(function () use ($task, $to, $actor, $note, $pageKey) {
            $old = ['status' => $task->status];

            $task->forceFill([
                'status' => $to,
                'completion_note' => $note,
                'done_by' => $actor->id,
                'done_at' => now(),
            ])->save();

            AuditLogger::record('update', $task, old: $old,
                new: ['status' => $to, 'completion_note' => $note],
                module: 'visits', pageKey: $pageKey,
                reason: "Task {$to} — {$task->task}");

            return $task;
        });
    }
}
