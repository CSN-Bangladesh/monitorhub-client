<?php

namespace CsnMonitor\Support;

use Throwable;

/**
 * Tracks in-flight mail so a send failure can be reported with full mail
 * info: mailable class, recipients, subject, mailer, and the exact app
 * file/line/controller that called Mail::send()/queue().
 *
 * Laravel has no "mail failed" event: sync failures throw (the exception
 * reporter attaches pendingContext()), queued failures surface as job
 * failures (handleJobFailed()). MessageSent clears the pending entry.
 */
class MailTracker
{
    private static $pending = [];

    private static $lastSent = null;

    public static function reset(): void
    {
        self::$pending = [];
        self::$lastSent = null;
    }

    public static function onSending($event): void
    {
        try {
            if (! MonitorReporter::truthy(config('monitor.capture_mail', true))) {
                return;
            }

            $message = isset($event->message) ? $event->message : null;
            $data = isset($event->data) && is_array($event->data) ? $event->data : [];

            self::$pending[] = [
                'context' => self::extract($message, $data),
                'started_at' => microtime(true),
            ];

            if (count(self::$pending) > 20) {
                self::$pending = array_slice(self::$pending, -20);
            }
        } catch (Throwable $throwable) {
        }
    }

    public static function onSent($event): void
    {
        try {
            $sent = array_pop(self::$pending);
            if ($sent) {
                self::$lastSent = $sent['context'];
            }
        } catch (Throwable $throwable) {
        }
    }

    /** Mail currently being sent (failure in progress), if recent. */
    public static function pendingContext(): ?array
    {
        $latest = end(self::$pending);

        if (! $latest || (microtime(true) - $latest['started_at']) > 300) {
            return null;
        }

        return array_merge($latest['context'], ['status' => 'failed']);
    }

    public static function lastSent(): ?array
    {
        return self::$lastSent;
    }

    /**
     * Extract full mail info from a Symfony Email / Swift_Message (duck-typed
     * so no hard illuminate/mail dependency) plus the event view data.
     */
    public static function extract($message, array $data = [], ?array $callSite = null): array
    {
        $info = [
            'mailable' => self::mailableClass($message, $data),
            'subject' => null,
            'from' => [],
            'to' => [],
            'cc' => [],
            'bcc' => [],
            'reply_to' => [],
            'mailer' => isset($data['mailer']) && is_string($data['mailer'])
                ? $data['mailer']
                : config('mail.default'),
            'attachments' => [],
            'call_site' => $callSite === null ? self::callSite() : $callSite,
            'data_keys' => array_slice(array_map('strval', array_keys($data)), 0, 50),
        ];

        if (is_object($message)) {
            try {
                if (method_exists($message, 'getSubject')) {
                    $subject = $message->getSubject();
                    $info['subject'] = is_string($subject) ? MonitorReporter::truncate($subject, 500) : null;
                }
                foreach (['from' => 'getFrom', 'to' => 'getTo', 'cc' => 'getCc', 'bcc' => 'getBcc', 'reply_to' => 'getReplyTo'] as $key => $method) {
                    if (method_exists($message, $method)) {
                        $info[$key] = self::addresses($message->$method());
                    }
                }
                if (method_exists($message, 'getAttachments')) {
                    foreach ((array) $message->getAttachments() as $attachment) {
                        $info['attachments'][] = [
                            'filename' => is_object($attachment) && method_exists($attachment, 'getFilename')
                                ? $attachment->getFilename() : null,
                            'content_type' => is_object($attachment) && method_exists($attachment, 'getContentType')
                                ? $attachment->getContentType() : null,
                        ];
                        if (count($info['attachments']) >= 20) {
                            break;
                        }
                    }
                }
            } catch (Throwable $throwable) {
            }
        }

        return $info;
    }

    public static function addresses($value): array
    {
        $result = [];

        if (is_string($value)) {
            return [['email' => $value, 'name' => null]];
        }

        if (! is_array($value)) {
            $value = $value ? [$value] : [];
        }

        foreach ($value as $key => $address) {
            if (is_object($address)) {
                $result[] = [
                    'email' => method_exists($address, 'getAddress') ? $address->getAddress() : null,
                    'name' => method_exists($address, 'getName') ? $address->getName() : null,
                ];
            } elseif (is_string($address)) {
                // Swift_Message style: ['email' => 'Name'] or plain list.
                $result[] = is_string($key)
                    ? ['email' => $key, 'name' => $address]
                    : ['email' => $address, 'name' => null];
            }
            if (count($result) >= 50) {
                break;
            }
        }

        return $result;
    }

    private static function mailableClass($message, array $data): ?string
    {
        if (isset($data['mailable']) && is_object($data['mailable'])) {
            return get_class($data['mailable']);
        }

        // Backtrace args: Mail::send($mailable) / ->send($mailable) frames.
        try {
            foreach (debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT, 40) as $frame) {
                foreach ((array) ($frame['args'] ?? []) as $arg) {
                    if (is_object($arg) && self::isMailable($arg)) {
                        return get_class($arg);
                    }
                }
                if (isset($frame['object']) && self::isMailable($frame['object'])) {
                    return get_class($frame['object']);
                }
            }
        } catch (Throwable $throwable) {
        }

        // Symfony header some Laravel versions attach.
        try {
            if (is_object($message) && method_exists($message, 'getHeaders')) {
                $headers = $message->getHeaders();
                if (is_object($headers) && method_exists($headers, 'get')) {
                    $header = $headers->get('X-Laravel-Mailable');
                    if ($header && method_exists($header, 'getValue')) {
                        return (string) $header->getValue();
                    }
                }
            }
        } catch (Throwable $throwable) {
        }

        return null;
    }

    private static function isMailable($object): bool
    {
        $class = get_class($object);

        return $class === 'Illuminate\\Mail\\Mailable'
            || is_subclass_of($class, 'Illuminate\\Mail\\Mailable');
    }

    /**
     * First app-code frame that triggered the mail send — the controller /
     * service line the developer needs. Vendor and package frames skipped.
     */
    public static function callSite(): ?array
    {
        try {
            foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 60) as $frame) {
                $file = $frame['file'] ?? null;
                if (! $file || ! MonitorReporter::isInApp($file)) {
                    continue;
                }

                return [
                    'file' => $file,
                    'relative_path' => MonitorReporter::relativePath($file),
                    'line' => $frame['line'] ?? null,
                    'class' => $frame['class'] ?? null,
                    'function' => $frame['function'] ?? null,
                    'context' => MonitorReporter::sourceContext($file, $frame['line'] ?? null),
                ];
            }
        } catch (Throwable $throwable) {
        }

        return null;
    }

    /**
     * Queued mailable job failure: extract mailable class from the serialized
     * command WITHOUT unserializing it, then report with full mail context.
     * Returns true when this was a mail job and was reported.
     */
    public static function handleJobFailed($event): bool
    {
        try {
            if (! MonitorReporter::truthy(config('monitor.capture_mail', true))) {
                return false;
            }

            $exception = isset($event->exception) ? $event->exception : null;
            if (! $exception instanceof Throwable) {
                return false;
            }

            $job = isset($event->job) ? $event->job : null;
            $payload = [];
            if (is_object($job) && method_exists($job, 'payload')) {
                $payload = (array) $job->payload();
            }

            $mail = self::mailFromJobPayload($payload);
            $pending = self::pendingContext();

            if ($mail === null && $pending === null) {
                return false;
            }

            if ($mail === null) {
                $mail = $pending;
            } elseif ($pending !== null) {
                // Pending (from MessageSending inside the worker) has the
                // recipients/subject; payload has the mailable class.
                $mail = array_merge($pending, array_filter($mail, function ($value) {
                    return $value !== null && $value !== [];
                }));
            }

            $mail['status'] = 'failed';
            $mail['error_class'] = get_class($exception);
            $mail['error_message'] = MonitorReporter::truncate($exception->getMessage(), 1000);

            if (MonitorReporter::alreadyReported($exception)) {
                return true;
            }

            MonitorReporter::reportException($exception, null, MonitorReporter::LEVEL_ERROR, [
                'mail' => $mail,
            ], ['mail' => 'failed']);

            return true;
        } catch (Throwable $throwable) {
            return false;
        }
    }

    /** Parse SendQueuedMailable payload; never unserialize untrusted data. */
    public static function mailFromJobPayload(array $payload): ?array
    {
        $command = null;
        if (isset($payload['data']['command']) && is_string($payload['data']['command'])) {
            $command = $payload['data']['command'];
        }

        $displayName = isset($payload['displayName']) && is_string($payload['displayName'])
            ? $payload['displayName'] : null;

        $isMailJob = ($command !== null && strpos($command, 'SendQueuedMailable') !== false)
            || $displayName === 'Illuminate\\Mail\\SendQueuedMailable';

        if (! $isMailJob) {
            return null;
        }

        $mailable = null;
        if ($command !== null
            && preg_match('/O:\d+:"([^"]+)":\d+:\{s:\d+:"mailable";O:\d+:"([^"]+)"/', $command, $matches) === 1) {
            $mailable = $matches[2];
        } elseif ($command !== null
            && preg_match_all('/O:\d+:"([A-Za-z0-9_\\\\]+)"/', $command, $all) > 0) {
            foreach ($all[1] as $class) {
                if (strpos($class, 'Illuminate\\') !== 0) {
                    $mailable = $class;
                    break;
                }
            }
        }

        return [
            'mailable' => $mailable,
            'subject' => null,
            'from' => [], 'to' => [], 'cc' => [], 'bcc' => [], 'reply_to' => [],
            'mailer' => config('mail.default'),
            'attachments' => [],
            'call_site' => null,
            'queued' => true,
            'queue' => isset($payload['queue']) ? $payload['queue'] : null,
        ];
    }
}
