<?php

namespace CsnMonitor\Tests;

use CsnMonitor\Monitor;
use CsnMonitor\Support\MailTracker;
use CsnMonitor\Support\MonitorReporter;
use CsnMonitor\Support\QueryIssueCollector;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class MonitorReporterTest extends TestCase
{
    protected function setUp(): void
    {
        MailTracker::reset();
        MonitorReporter::setJobContext(null);
    }

    private function throwFromApp(): RuntimeException
    {
        try {
            throw new RuntimeException('Boom for user 12345', 7, new RuntimeException('Root cause 99'));
        } catch (RuntimeException $e) {
            return $e;
        }
    }

    public function test_culprit_is_app_throw_site_with_relative_path_and_context(): void
    {
        $payload = MonitorReporter::buildPayload($this->throwFromApp());

        $this->assertSame('tests/MonitorReporterTest.php', $payload['culprit']['relative_path']);
        $this->assertTrue($payload['culprit']['is_throw_site']);
        $this->assertNotNull($payload['culprit']['context']);
        $this->assertStringContainsString('Boom for user', $payload['culprit']['context']['line']);
        $this->assertSame('tests/MonitorReporterTest.php', $payload['relative_file']);
    }

    public function test_frames_marked_in_app_and_vendor_not(): void
    {
        $payload = MonitorReporter::buildPayload($this->throwFromApp());

        $this->assertTrue($payload['frames'][0]['in_app']);
        foreach ($payload['frames'] as $frame) {
            $this->assertArrayHasKey('in_app', $frame);
            $this->assertArrayHasKey('relative_path', $frame);
            if ($frame['file'] && strpos($frame['file'], '/vendor/') !== false) {
                $this->assertFalse($frame['in_app']);
            }
        }
    }

    public function test_payload_has_fingerprint_previous_environment_and_tags(): void
    {
        $payload = MonitorReporter::buildPayload(
            $this->throwFromApp(), null, MonitorReporter::LEVEL_ERROR,
            ['order_id' => 42, 'api_token' => 'leak'], ['feature' => 'checkout']
        );

        $this->assertSame(40, strlen($payload['fingerprint']));
        $this->assertSame('Root cause 99', $payload['previous'][0]['message']);
        $this->assertSame('testing', $payload['environment']);
        $this->assertSame('test-release', $payload['release']);
        $this->assertSame('checkout', $payload['tags']['feature']);
        $this->assertSame(42, $payload['context']['extra']['order_id']);
        $this->assertSame('***redacted***', $payload['context']['extra']['api_token']);
        $this->assertSame('console', $payload['context']['runtime']);
    }

    public function test_fingerprint_groups_same_bug_with_different_ids(): void
    {
        $make = function ($id) { return new RuntimeException('User '.$id.' not found'); };
        $a = MonitorReporter::buildPayload($make(111));
        $b = MonitorReporter::buildPayload($make(222));

        $this->assertSame($a['fingerprint'], $b['fingerprint']);
    }

    public function test_sanitize_redacts_variants_and_bounds_payload(): void
    {
        $clean = MonitorReporter::sanitize([
            'user' => ['password' => 'x', 'access_token' => 'y', 'name' => 'Omar'],
            'Authorization' => 'Bearer abc',
            'otp_code' => '123456',
            'note' => str_repeat('a', 5000),
            'file' => new \stdClass,
        ]);

        $this->assertSame('***redacted***', $clean['user']['password']);
        $this->assertSame('***redacted***', $clean['user']['access_token']);
        $this->assertSame('Omar', $clean['user']['name']);
        $this->assertSame('***redacted***', $clean['Authorization']);
        $this->assertSame('***redacted***', $clean['otp_code']);
        $this->assertLessThanOrEqual(2000, strlen($clean['note']));
        $this->assertSame('[object stdClass]', $clean['file']);
    }

    public function test_response_body_redacted(): void
    {
        $json = MonitorReporter::sanitizeResponseBody('{"token":"abc123","name":"Omar"}');
        $this->assertStringNotContainsString('abc123', $json);
        $this->assertStringContainsString('Omar', $json);

        $text = MonitorReporter::sanitizeResponseBody('Authorization: Bearer secret-token-value');
        $this->assertStringNotContainsString('secret-token-value', $text);
    }

    public function test_url_token_segment_masked(): void
    {
        $request = Request::create('https://example.com/reset-password/abcdef123456?api_key=xyz&page=2');
        $url = MonitorReporter::sanitizedUrl($request);

        $this->assertStringNotContainsString('abcdef123456', $url);
        $this->assertStringNotContainsString('xyz', $url);
        $this->assertStringContainsString('page=2', $url);
    }

    public function test_reporter_never_throws_without_laravel_app(): void
    {
        // No Bus dispatcher bound: dispatch fails internally, must be swallowed.
        Monitor::captureException(new RuntimeException('handled'), Monitor::LEVEL_WARNING);
        MonitorReporter::reportException(new RuntimeException('unhandled'));
        $this->addToAssertionCount(1);
    }

    public function test_mail_extract_full_info_and_call_site(): void
    {
        $message = new class
        {
            public function getSubject()
            {
                return 'Invoice ready';
            }

            public function getFrom()
            {
                return [new class
                {
                    public function getAddress()
                    {
                        return 'billing@example.com';
                    }

                    public function getName()
                    {
                        return 'Billing';
                    }
                }];
            }

            public function getTo()
            {
                return ['client@example.com' => 'Client'];
            }

            public function getCc()
            {
                return [];
            }

            public function getBcc()
            {
                return [];
            }

            public function getReplyTo()
            {
                return [];
            }

            public function getAttachments()
            {
                return [];
            }
        };

        $info = MailTracker::extract($message, ['invoice' => 1], [
            'file' => __FILE__, 'relative_path' => 'tests/MonitorReporterTest.php',
            'line' => 10, 'class' => 'App\\Http\\Controllers\\InvoiceController',
            'function' => 'send', 'context' => null,
        ]);

        $this->assertSame('Invoice ready', $info['subject']);
        $this->assertSame('client@example.com', $info['to'][0]['email']);
        $this->assertSame('billing@example.com', $info['from'][0]['email']);
        $this->assertSame('smtp', $info['mailer']);
        $this->assertSame('App\\Http\\Controllers\\InvoiceController', $info['call_site']['class']);
    }

    public function test_pending_mail_attached_to_error_payload(): void
    {
        $event = new \stdClass;
        $event->message = new class
        {
            public function getSubject()
            {
                return 'Welcome';
            }

            public function getFrom()
            {
                return [];
            }

            public function getTo()
            {
                return ['a@example.com'];
            }

            public function getCc()
            {
                return [];
            }

            public function getBcc()
            {
                return [];
            }

            public function getReplyTo()
            {
                return [];
            }

            public function getAttachments()
            {
                return [];
            }
        };
        $event->data = [];

        MailTracker::onSending($event);
        $payload = MonitorReporter::buildPayload(new RuntimeException('SMTP connect failed'));

        $this->assertSame('failed', $payload['mail']['status']);
        $this->assertSame('Welcome', $payload['mail']['subject']);
        $this->assertSame('a@example.com', $payload['mail']['to'][0]['email']);
        // Call site must point at app code (this test), never vendor/package.
        $this->assertSame('tests/MonitorReporterTest.php', $payload['mail']['call_site']['relative_path']);

        MailTracker::onSent($event);
        $this->assertNull(MailTracker::pendingContext());
    }

    public function test_queued_mailable_payload_parsed_without_unserialize(): void
    {
        $command = 'O:34:"Illuminate\\Mail\\SendQueuedMailable":1:{s:8:"mailable";O:22:"App\\Mail\\InvoiceMail":0:{}}';
        $mail = MailTracker::mailFromJobPayload([
            'displayName' => 'Illuminate\\Mail\\SendQueuedMailable',
            'data' => ['command' => $command],
            'queue' => 'mail',
        ]);

        $this->assertSame('App\\Mail\\InvoiceMail', $mail['mailable']);
        $this->assertTrue($mail['queued']);
        $this->assertNull(MailTracker::mailFromJobPayload(['displayName' => 'App\\Jobs\\Other']));
    }

    public function test_query_collector_normalizes_literals_and_masks_sensitive_bindings(): void
    {
        QueryIssueCollector::configure(2, 5, 2, dirname(__DIR__));
        QueryIssueCollector::reset();

        foreach ([["select * from users where id in (1, 2, 3) and name = 'secret-name'", [1]], ["select * from users where id in (4, 5) and name = 'other'", [2]]] as $q) { QueryIssueCollector::record($q[0], $q[1]); }
        foreach ([['hashvalue', 1], ['hashvalue2', 2]] as $b) { QueryIssueCollector::record('update users set password = ? where id = ?', $b); }

        $issues = QueryIssueCollector::flush();
        $encoded = json_encode($issues);

        $this->assertStringNotContainsString('secret-name', $encoded);
        $this->assertStringNotContainsString('hashvalue', $encoded);
        $this->assertNotEmpty($issues);
    }
}
