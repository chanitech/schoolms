<?php

namespace App\Console\Commands;

use App\Models\School;
use App\Services\SmsService;
use Illuminate\Console\Command;

class SmsTest extends Command
{
    protected $signature = 'sms:test {phone : Tanzanian phone number, e.g. 0712345678} {message=Test message from ShulePRO}
        {--school= : School code, to send with that school\'s own sender name as its pages do}';

    protected $description = 'Send a single test SMS via Beem Africa to verify BEEM_API_KEY/BEEM_SECRET_KEY are working.';

    public function handle(SmsService $sms): int
    {
        // Without a school the command has no school's sender name and uses
        // BEEM_SENDER_ID, which can differ from what the school's pages send with.
        if ($slug = $this->option('school')) {
            $school = School::where('slug', strtolower(trim($slug)))->first();
            if (! $school) {
                $this->error("No school with the code {$slug}.");
                return self::FAILURE;
            }
            app()->instance('currentSchool', $school);
        }

        $normalized = $sms->normalizePhone($this->argument('phone'));
        if (! $normalized) {
            $this->error('Not a valid Tanzanian phone number: ' . $this->argument('phone'));
            return self::FAILURE;
        }

        $this->info("Sending to {$normalized} as sender " . ($sms->senderId() ?: '(none)') . '...');
        $result = $sms->sendSingle($this->argument('phone'), $this->argument('message'), 'custom');

        if ($result['sent'] > 0) {
            $this->info('Sent successfully. Check sms_logs table or the phone for delivery.');
            return self::SUCCESS;
        }

        $this->error('Failed: ' . ($result['error'] ?? 'unknown error'));
        return self::FAILURE;
    }
}
