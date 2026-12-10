<?php

namespace App\Providers;

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Carbon\Carbon;
use App\Observers\UserObserver;
use App\Models\User;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Carbon::macro('addBusinessDays', function ($days, $holidays = []) {
            $date = $this->copy();
            while ($days > 0) {
                $date->addDay();
                if (!$date->isWeekend() && !in_array($date->format('Y-m-d'), $holidays)) {
                    $days--;
                }
            }
            return $date;
        });

        User::observe(UserObserver::class);

        // Only HR and Admin may issue, edit or delete COC credits (flaw S1).
        Gate::define('manage-coc', fn (User $user) => $user->canManageCoc());

        Event::listen(ScheduledTaskFinished::class, fn (ScheduledTaskFinished $event) => $this->recordScheduledRun($event));
        Event::listen(ScheduledTaskFailed::class, fn (ScheduledTaskFailed $event) => $this->recordScheduledRun($event));
    }

    private function recordScheduledRun(ScheduledTaskFinished|ScheduledTaskFailed $event): void
    {
        $exit = $event->task->exitCode;
        DB::table('scheduled_job_runs')->insert([
            'job' => $event->task->getSummaryForDisplay(),
            'status' => $event instanceof ScheduledTaskFinished && $exit === 0 ? 'succeeded' : 'failed',
            'exit_code' => $exit,
            'finished_at' => now(),
        ]);
    }
}
