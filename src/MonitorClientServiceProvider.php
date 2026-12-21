<?php

namespace CsnMonitor;

use CsnMonitor\Http\Middleware\LogMonitorRequests;
use CsnMonitor\Support\ExceptionHandlerDecorator;
use CsnMonitor\Support\MailTracker;
use CsnMonitor\Support\MonitorReporter;
use CsnMonitor\Support\QueryIssueCollector;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use Throwable;

class MonitorClientServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/monitor.php', 'monitor');

        // Wrap Laravel's real exception handler so every reportable exception
        // is captured automatically — no changes needed in the app's own Handler.
        $this->app->extend(ExceptionHandler::class, function (ExceptionHandler $handler) {
            return new ExceptionHandlerDecorator($handler);
        });
    }

    public function boot(): void
    {
        try {
            $this->publishes([
                __DIR__.'/../config/monitor.php' => config_path('monitor.php'),
            ], 'monitor-config');
        } catch (Throwable $throwable) {
        }

        // Auto-attach the request logger to the configured route middleware
        // groups (default: web + api). Guarded: console/queue boots may not
        // have an HTTP kernel bound the same way.
        try {
            if ($this->app->bound(Kernel::class)) {
                $kernel = $this->app->make(Kernel::class);
                if (method_exists($kernel, 'appendMiddlewareToGroup')) {
                    foreach ((array) config('monitor.auto_middleware_groups', []) as $group) {
                        $kernel->appendMiddlewareToGroup($group, LogMonitorRequests::class);
                    }
                }
            }
        } catch (Throwable $throwable) {
        }

        $this->registerQueryListener();
        $this->registerMailListeners();
        $this->registerQueueListeners();
    }

    private function registerQueryListener(): void
    {
        try {
            QueryIssueCollector::configure(
                config('monitor.query_issue_threshold', 15),
                config('monitor.query_issue_max_issues', 5),
                config('monitor.query_issue_max_samples', 2),
                function_exists('base_path') ? base_path() : null
            );

            if (! MonitorReporter::truthy(config('monitor.capture_query_issues', true))
                || ! MonitorReporter::shouldHandle()) {
                return;
            }

            if (! class_exists(DB::class)) {
                return;
            }

            DB::listen(function ($query): void {
                try {
                    QueryIssueCollector::record(
                        isset($query->sql) ? (string) $query->sql : '',
                        isset($query->bindings) && is_array($query->bindings) ? $query->bindings : [],
                        isset($query->time) ? (float) $query->time : 0.0
                    );
                } catch (Throwable $throwable) {
                }
            });
        } catch (Throwable $throwable) {
        }
    }

    private function registerMailListeners(): void
    {
        try {
            if (! MonitorReporter::truthy(config('monitor.capture_mail', true))) {
                return;
            }

            $events = $this->app->make('events');
            if (! is_object($events) || ! method_exists($events, 'listen')) {
                return;
            }

            // String event names: no hard illuminate/mail dependency.
            $events->listen('Illuminate\\Mail\\Events\\MessageSending', function ($event): void {
                MailTracker::onSending($event);
            });
            $events->listen('Illuminate\\Mail\\Events\\MessageSent', function ($event): void {
                MailTracker::onSent($event);
            });
        } catch (Throwable $throwable) {
        }
    }

    private function registerQueueListeners(): void
    {
        try {
            $events = $this->app->make('events');
            if (! is_object($events) || ! method_exists($events, 'listen')) {
                return;
            }

            $events->listen('Illuminate\\Queue\\Events\\JobProcessing', function ($event): void {
                try {
                    MonitorReporter::setJobContext(self::jobContext($event));
                    QueryIssueCollector::reset();
                } catch (Throwable $throwable) {
                }
            });

            $clear = function ($event): void {
                MonitorReporter::setJobContext(null);
                QueryIssueCollector::reset();
            };
            $events->listen('Illuminate\\Queue\\Events\\JobProcessed', $clear);

            $events->listen('Illuminate\\Queue\\Events\\JobFailed', function ($event): void {
                try {
                    MonitorReporter::setJobContext(self::jobContext($event));

                    // Queued mail failure gets full mail info; other job
                    // failures are reported by the exception handler with
                    // this job context attached.
                    MailTracker::handleJobFailed($event);
                } catch (Throwable $throwable) {
                } finally {
                    MonitorReporter::setJobContext(null);
                    QueryIssueCollector::reset();
                }
            });
        } catch (Throwable $throwable) {
        }
    }

    private static function jobContext($event): array
    {
        $job = isset($event->job) ? $event->job : null;
        $payload = [];
        if (is_object($job) && method_exists($job, 'payload')) {
            try {
                $payload = (array) $job->payload();
            } catch (Throwable $throwable) {
                $payload = [];
            }
        }

        return [
            'connection' => isset($event->connectionName) ? $event->connectionName : null,
            'queue' => is_object($job) && method_exists($job, 'getQueue') ? $job->getQueue() : ($payload['queue'] ?? null),
            'job' => $payload['displayName'] ?? (is_object($job) && method_exists($job, 'resolveName') ? $job->resolveName() : null),
            'attempts' => is_object($job) && method_exists($job, 'attempts') ? $job->attempts() : null,
            'uuid' => $payload['uuid'] ?? null,
        ];
    }
}
