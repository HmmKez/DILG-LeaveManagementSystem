<?php

namespace App\Services;

use App\Models\Leave;
use App\Models\OvertimeRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class RequestListNotifications
{
    public function unreadCount(User $user): int
    {
        $count = 0;
        foreach ($this->queries($user) as $type => $query) {
            $count += $this->unread($query, $user, $type)->count();
        }

        return $count;
    }

    public function markSeen(User $user): void
    {
        foreach ($this->queries($user) as $type => $query) {
            $table = $query->getModel()->getTable();
            $this->unread($query, $user, $type)
                ->select("{$table}.id")
                ->selectRaw("{$this->version($table)} as request_version")
                ->chunkById(200, function ($requests) use ($user, $type) {
                    $reads = $requests->map(fn ($request) => [
                        'user_id' => $user->id,
                        'role' => $user->role,
                        'request_type' => $type,
                        'request_id' => $request->id,
                        'request_version' => $request->request_version,
                        'read_at' => now(),
                    ])->all();

                    DB::table('request_list_reads')->insertOrIgnore($reads);
                });
        }
    }

    private function queries(User $user): array
    {
        $leaves = Leave::query();
        $ctos = OvertimeRequest::query();

        switch ($user->role) {
            case 'admin':
                $leaves->where('status', 'pending')->where('admin_status', 'pending')->where('hr_status', 'pending');
                $ctos->where('status', 'pending')->where('admin_status', 'pending')->where('hr_status', 'pending');
                break;
            case 'hr':
                $leaves->where('status', 'pending')->where('admin_status', 'approved')->where('hr_status', 'pending');
                $ctos->where('status', 'pending')->where('admin_status', 'Ready for Review')->where('hr_status', 'pending');
                break;
            case 'supervisor':
                $leaves->where('status', 'approved');
                $ctos->where('status', 'approved');
                break;
            default:
                return [];
        }

        return ['leave' => $leaves, 'cto' => $ctos];
    }

    private function unread(Builder $query, User $user, string $type): Builder
    {
        $table = $query->getModel()->getTable();

        return $query->whereNotExists(function ($read) use ($user, $type, $table) {
            $read->selectRaw('1')->from('request_list_reads')
                ->where('user_id', $user->id)
                ->where('role', $user->role)
                ->where('request_type', $type)
                ->whereColumn('request_id', "{$table}.id")
                ->whereRaw("request_version = {$this->version($table)}");
        });
    }

    private function version(string $table): string
    {
        return "COALESCE({$table}.updated_at, {$table}.created_at, '1970-01-01 00:00:00')";
    }
}
