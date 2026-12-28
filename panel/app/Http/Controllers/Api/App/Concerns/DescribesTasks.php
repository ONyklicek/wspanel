<?php

namespace App\Http\Controllers\Api\App\Concerns;

use App\Models\AgentTask;
use App\Models\GameServer;
use App\Models\Site;
use Illuminate\Http\JsonResponse;

/** A background task as the mobile API shows it. Never its raw output: that may carry a password. */
trait DescribesTasks
{
    /** @return array<string, mixed> */
    private function task(AgentTask $t): array
    {
        $running = $t->isRunning();

        return ['id' => $t->id, 'op' => $t->op, 'status' => $running ? 'running' : $t->status,
            'title' => ! $running && $t->status === AgentTask::DONE ? $t->done_title : $t->title,
            'detail' => $running ? null : ($t->status === AgentTask::DONE ? $t->body : $t->error),
            'site_id' => $t->subject_type === (new Site)->getMorphClass() ? (int) $t->subject_id : null,
            'game_id' => $t->subject_type === (new GameServer)->getMorphClass() ? (int) $t->subject_id : null,
            'started_at' => $t->started_at?->toIso8601String(), 'finished_at' => $t->finished_at?->toIso8601String()];
    }

    /** Started: 202 with the task to follow; done at once (null): 200 without one. */
    private function started(?AgentTask $task): JsonResponse
    {
        return response()->json(['data' => ['task' => $task === null ? null : $this->task($task)]], $task === null ? 200 : 202);
    }
}
