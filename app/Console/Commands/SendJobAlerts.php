<?php

namespace App\Console\Commands;

use App\Mail\MustafizNotificationMail;
use App\Models\PostJob;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class SendJobAlerts extends Command
{
    protected $signature = 'alerts:send';
    protected $description = 'Send email notifications for active job alerts matching newly posted open jobs.';

    public function handle(): int
    {
        $alerts = DB::table('job_alerts')->where('is_active', true)->get();
        $sentCount = 0;

        foreach ($alerts as $alert) {
            $user = User::find($alert->user_id);
            if (!$user || !$user->email) {
                continue;
            }

            // Respect user email preference
            $prefs = DB::table('user_settings')->where('user_id', $user->id)->first();
            if ($prefs && !$prefs->email_job_alerts) {
                continue;
            }

            // Respect frequency: weekly alerts only fire once a week (#37).
            $windowDays = $alert->frequency === 'weekly' ? 7 : 1;
            if ($alert->last_sent_at && \Carbon\Carbon::parse($alert->last_sent_at)->gt(now()->subDays($windowDays))) {
                continue;
            }
            $since = $alert->last_sent_at ?: now()->subDays($windowDays);

            $query = PostJob::where('status', 'open')->where('created_at', '>', $since);
            if (!empty($alert->keyword)) {
                $query->where('title', 'like', '%' . escapeLike($alert->keyword) . '%');
            }
            if (!empty($alert->category)) {
                $query->where('category', 'like', '%' . escapeLike($alert->category) . '%');
            }
            if (!empty($alert->location)) {
                $query->where('location', 'like', '%' . escapeLike($alert->location) . '%');
            }

            $matches = $query->limit(5)->get();
            if ($matches->isEmpty()) {
                // Do NOT stamp last_sent_at: that burned the daily/weekly
                // window and jobs posted right after a no-match run were
                // never sent.
                continue;
            }

            try {
                $frontendUrl = frontendUrl();
                $titles = $matches->pluck('title')->implode(', ');
                Mail::to($user->email)->send(new MustafizNotificationMail(
                    $matches->count() . ' new matching job(s) on Mustafiz Foundation',
                    'Your Job Alert Matches',
                    [
                        'We found ' . $matches->count() . ' new open job(s) matching your saved alert.',
                        'Positions: ' . $titles,
                    ],
                    $user->name ?: 'there',
                    [
                        'Keyword' => $alert->keyword ?: 'Any',
                        'Category' => $alert->category ?: 'Any',
                        'Location' => $alert->location ?: 'Any',
                    ],
                    'Browse Matching Jobs',
                    $frontendUrl . '/jobs' . ($alert->keyword ? '?q=' . urlencode($alert->keyword) : '')
                ));

                DB::table('job_alerts')->where('id', $alert->id)->update([
                    'last_sent_at' => now(),
                    'updated_at' => now(),
                ]);

                DB::table('user_notifications')->insert([
                    'user_id' => $user->id,
                    'type' => 'job_alert',
                    'title' => $matches->count() . ' new job alert match(es)',
                    'message' => $titles,
                    'link' => '/jobs' . ($alert->keyword ? '?q=' . urlencode($alert->keyword) : ''),
                    'is_read' => false,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $sentCount++;
            } catch (\Throwable $e) {
                Log::warning('Job alert send failed: ' . $e->getMessage());
            }
        }

        $this->info("Sent {$sentCount} job alert email(s).");
        return self::SUCCESS;
    }
}
