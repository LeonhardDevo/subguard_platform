<?php

namespace Tests\Unit\Jobs;

use App\Jobs\SendEmailJob;
use App\Models\EmailLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

class SendEmailJobTest extends TestCase
{
    use RefreshDatabase;

    private function sentMessages(): array
    {
        return $this->app->make('mailer')->getSymfonyTransport()->messages()->all();
    }

    public function test_job_is_queued_on_the_emails_queue_with_retry_settings(): void
    {
        $job = new SendEmailJob('customer@example.com', 'Payment Failed', 'payment_failed');

        $this->assertSame('emails', $job->queue);
        $this->assertSame(3, $job->tries);
        $this->assertSame(30, $job->backoff);
    }

    public function test_sends_the_template_and_records_the_delivery(): void
    {
        $this->freezeSecond();
        $data = ['customer_name' => 'Jane Roe', 'amount' => 42.5, 'currency' => 'USD'];

        (new SendEmailJob('customer@example.com', 'Payment Failed', 'payment_failed', $data))->handle();

        $log = EmailLog::query()->where('to', 'customer@example.com')->sole();
        $this->assertSame('Payment Failed', $log->subject);
        $this->assertSame('payment_failed', $log->template);
        $this->assertSame('sent', $log->status);
        $this->assertTrue(now()->equalTo($log->sent_at));
        $this->assertNull($log->error);
        $this->assertEquals($data, $log->metadata);

        $messages = $this->sentMessages();
        $this->assertCount(1, $messages);

        $email = $messages[0]->getOriginalMessage();
        $this->assertSame('customer@example.com', $email->getTo()[0]->getAddress());
        $this->assertSame('Payment Failed', $email->getSubject());
        $this->assertStringContainsString('Hello Jane Roe,', $email->getHtmlBody());
        $this->assertStringContainsString('USD 42.50', $email->getHtmlBody());
    }

    public function test_unknown_template_marks_the_log_as_failed_and_rethrows(): void
    {
        $job = new SendEmailJob('customer@example.com', 'Missing', 'template_that_does_not_exist');

        try {
            $job->handle();
            $this->fail('Sending an unknown template should throw.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('emails.template_that_does_not_exist', $e->getMessage());
        }

        $log = EmailLog::query()->where('to', 'customer@example.com')->sole();
        $this->assertSame('failed', $log->status);
        $this->assertStringContainsString('emails.template_that_does_not_exist', $log->error);
        $this->assertNull($log->sent_at);
        $this->assertCount(0, $this->sentMessages());
    }

    public function test_permanent_failure_is_logged(): void
    {
        Log::spy();

        (new SendEmailJob('customer@example.com', 'Payment Failed', 'payment_failed'))
            ->failed(new RuntimeException('SMTP server unreachable'));

        Log::shouldHaveReceived('error')
            ->once()
            ->with('SendEmailJob failed permanently', [
                'to' => 'customer@example.com',
                'template' => 'payment_failed',
                'error' => 'SMTP server unreachable',
            ]);
    }
}
