<?php

namespace CsnMonitor\Support;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Wraps the app's real exception handler so every exception is captured
 * for the monitor with zero changes needed in the client app's own
 * Handler.php / bootstrap/app.php.
 */
class ExceptionHandlerDecorator implements ExceptionHandler
{
    private $handler;

    public function __construct(ExceptionHandler $handler)
    {
        $this->handler = $handler;
    }

    public function report(Throwable $e): void
    {
        try {
            if ($this->handler->shouldReport($e) && ! MonitorReporter::alreadyReported($e)) {
                $request = null;
                try {
                    $request = app()->runningInConsole() ? null : request();
                } catch (Throwable $throwable) {
                    $request = null;
                }
                MonitorReporter::reportException($e, $request, MonitorReporter::LEVEL_CRITICAL);
            }
        } catch (Throwable $throwable) {
            // Telemetry must never block the app's own reporting.
        }

        $this->handler->report($e);
    }

    public function shouldReport(Throwable $e): bool
    {
        return $this->handler->shouldReport($e);
    }

    public function render($request, Throwable $e): Response
    {
        return $this->handler->render($request, $e);
    }

    public function renderForConsole($output, Throwable $e): void
    {
        $this->handler->renderForConsole($output, $e);
    }
}
