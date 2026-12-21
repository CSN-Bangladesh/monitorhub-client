<?php

namespace CsnMonitor\Support;

use CsnMonitor\Jobs\ReportAccessLogToMonitor;
use CsnMonitor\Jobs\ReportErrorToMonitor;
use DateTimeInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use SplFileObject;
use Throwable;

class MonitorReporter
{
    const LEVEL_CRITICAL = 'critical';
    const LEVEL_ERROR = 'error';
    const LEVEL_WARNING = 'warning';
    const LEVEL_INFO = 'info';

    private static $reporting = false;
    private static $reportedHashes = [];
    private static $jobContext = null;

    public static function levels(): array
    {
        return [self::LEVEL_CRITICAL, self::LEVEL_ERROR, self::LEVEL_WARNING, self::LEVEL_INFO];
    }

    public static function normalizeLevel($level, $fallback = null): string
    {
        if ($fallback === null) {
            $fallback = self::LEVEL_ERROR;
        }
        if (! is_string($level)) {
            return $fallback;
        }
        $normalized = strtolower(trim($level));

        return in_array($normalized, self::levels(), true) ? $normalized : $fallback;
    }

    public static function setJobContext(?array $context): void
    {
        self::$jobContext = $context;
    }

    public static function jobContext(): ?array
    {
        return self::$jobContext;
    }

    /** Sentry-style manual capture. Never throws. @param mixed $level */
    public static function captureException(Throwable $e, $level = null, ?Request $request = null, array $context = [], array $tags = []): void
    {
        try {
            if ($request === null && function_exists('app')) {
                try {
                    $app = app();
                    if (method_exists($app, 'runningInConsole') && ! $app->runningInConsole() && function_exists('request')) {
                        $candidate = request();
                        if ($candidate instanceof Request) {
                            $request = $candidate;
                        }
                    }
                } catch (Throwable $throwable) {
                    $request = null;
                }
            }
            self::reportException($e, $request, $level === null ? self::LEVEL_ERROR : $level, $context, $tags);
        } catch (Throwable $throwable) {
        }
    }

    public static function shouldHandle(): bool
    {
        return self::truthy(config('monitor.enabled')) && config('monitor.url') && config('monitor.project_key');
    }

    public static function truthy($value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_string($value)) {
            return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true);
        }

        return (bool) $value;
    }

    public static function isExceptPath(string $path): bool
    {
        $path = trim($path, '/');
        foreach ((array) config('monitor.except_paths', []) as $except) {
            $except = trim((string) $except, '/');
            if ($except === '') {
                continue;
            }
            if ($path === $except || strpos($path, $except.'/') === 0) {
                return true;
            }
        }

        return false;
    }

    /** Recursively redact sensitive fields; depth/items/string length capped; objects never leak raw. */
    public static function sanitize(array $data, int $depth = 0): array
    {
        if ($depth > 6) {
            return ['__truncated__' => 'max depth'];
        }
        $except = array_map('strtolower', (array) config('monitor.except_fields', []));
        $result = [];
        $count = 0;
        foreach ($data as $key => $value) {
            if (++$count > 100) {
                $result['__truncated__'] = 'max items';
                break;
            }
            if (self::isSensitiveKey((string) $key, $except)) {
                $result[$key] = '***redacted***';
            } elseif (is_array($value)) {
                $result[$key] = self::sanitize($value, $depth + 1);
            } else {
                $result[$key] = self::sanitizeValue($value);
            }
        }

        return $result;
    }

    public static function isSensitiveKey(string $key, array $except = []): bool
    {
        $normalized = strtolower(str_replace(['-', ' '], '_', $key));
        if (in_array($normalized, $except, true)) {
            return true;
        }
        foreach (['password', 'passwd', 'secret', 'token', 'api_key', 'apikey', 'authorization',
            'cookie', 'credit_card', 'card_number', 'cvv', 'cvc', 'otp', 'pin_code',
            'private_key', 'access_key', 'session_id', 'remember_token', 'client_secret'] as $needle) {
            if (strpos($normalized, $needle) !== false) {
                return true;
            }
        }

        return false;
    }

    public static function sanitizeValue($value)
    {
        if (is_string($value)) {
            return self::truncate($value, 2000);
        }
        if (is_int($value) || is_float($value) || is_bool($value) || $value === null) {
            return $value;
        }
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }
        if (is_object($value)) {
            if (method_exists($value, 'getClientOriginalName') && method_exists($value, 'getSize')) {
                try {
                    return [
                        '__file__' => self::truncate((string) $value->getClientOriginalName(), 255),
                        'size' => $value->getSize(),
                        'mime' => method_exists($value, 'getClientMimeType') ? $value->getClientMimeType() : null,
                    ];
                } catch (Throwable $throwable) {
                    return '[file]';
                }
            }

            return '[object '.get_class($value).']';
        }

        return '['.gettype($value).']';
    }

    public static function sanitizeResponseBody(?string $body, int $maxLength = 2000): ?string
    {
        if ($body === null || $body === '') {
            return $body;
        }
        $decoded = json_decode($body, true);
        if (is_array($decoded)) {
            $encoded = json_encode(self::sanitize($decoded));
            $body = is_string($encoded) ? $encoded : $body;
        } else {
            $body = preg_replace('/(Bearer\s+)[A-Za-z0-9._\-]+/i', '$1***redacted***', $body);
            $body = preg_replace('/("(?:password|token|secret|api_key|authorization)"\s*:\s*")[^"]*(")/i', '$1***redacted***$2', (string) $body);
        }
        if (strlen((string) $body) > $maxLength) {
            $body = self::truncate((string) $body, max(0, $maxLength - 14)).'...(truncated)';
        }

        return $body;
    }

    public static function alreadyReported(Throwable $e): bool
    {
        $hash = spl_object_hash($e);

        return isset(self::$reportedHashes[$hash]) && (time() - self::$reportedHashes[$hash]) < 300;
    }

    public static function markReported(Throwable $e): void
    {
        self::$reportedHashes[spl_object_hash($e)] = time();
        if (count(self::$reportedHashes) > 100) {
            asort(self::$reportedHashes);
            self::$reportedHashes = array_slice(self::$reportedHashes, -50, null, true);
        }
    }

    /** @param mixed $level */
    public static function reportException(Throwable $e, ?Request $request = null, $level = null, array $context = [], array $tags = []): void
    {
        if (self::$reporting) {
            return;
        }
        try {
            $normalizedLevel = $level === null ? self::LEVEL_CRITICAL : self::normalizeLevel($level, self::LEVEL_ERROR);
            if (! self::shouldHandle() || ($request && self::isExceptPath($request->path()))) {
                return;
            }
            foreach ($e->getTrace() as $frame) {
                if (in_array($frame['class'] ?? null, [ReportAccessLogToMonitor::class, ReportErrorToMonitor::class], true)) {
                    return;
                }
            }
            self::$reporting = true;
            try {
                Bus::dispatch(new ReportErrorToMonitor(self::buildPayload($e, $request, $normalizedLevel, $context, $tags)));
                self::markReported($e);
            } catch (Throwable $throwable) {
            } finally {
                self::$reporting = false;
            }
        } catch (Throwable $throwable) {
            self::$reporting = false;
        }
    }

    /** Full error payload. Additive fields only; existing keys unchanged. */
    public static function buildPayload(Throwable $e, ?Request $request = null, string $level = self::LEVEL_CRITICAL, array $context = [], array $tags = []): array
    {
        $frames = self::frames($e);
        $culprit = self::culprit($e, $frames);

        $mail = null;
        if (isset($context['mail']) && is_array($context['mail'])) {
            $mail = $context['mail'];
            unset($context['mail']);
        } elseif (class_exists(MailTracker::class)) {
            $mail = MailTracker::pendingContext();
        }

        $runtimeContext = $request ? self::requestContext($request) : [];
        $runtimeContext = array_merge($runtimeContext, [
            'environment' => self::environment(),
            'release' => config('monitor.release'),
            'host' => function_exists('gethostname') ? gethostname() : null,
            'php_version' => PHP_VERSION,
            'runtime' => $request ? 'http' : 'console',
            'route' => $request ? self::routeContext($request) : null,
            'user' => $request ? self::userContext($request) : null,
            'job' => self::$jobContext,
        ]);
        if ($context !== []) {
            $runtimeContext['extra'] = self::sanitize($context);
        }

        return [
            'exception_class' => get_class($e),
            'message' => self::truncate($e->getMessage() ?: '(no message)', 2000),
            'code' => $e->getCode(),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
            'relative_file' => self::relativePath($e->getFile()),
            'level' => $level,
            'trace' => self::truncate($e->getTraceAsString(), 20000),
            'frames' => $frames,
            'culprit' => $culprit,
            'fingerprint' => self::fingerprint($e, $culprit),
            'previous' => self::previousChain($e),
            'tags' => self::sanitizeTags($tags),
            'mail' => $mail,
            'environment' => self::environment(),
            'release' => config('monitor.release'),
            'url' => $request ? self::sanitizedUrl($request) : null,
            'method' => $request ? $request->method() : null,
            'request_data' => $request ? self::sanitize($request->all()) : null,
            'context' => $runtimeContext,
            'occurred_at' => self::nowIso(),
        ];
    }

    public static function fingerprint(Throwable $e, ?array $culprit = null): string
    {
        $location = $culprit && ! empty($culprit['relative_path'])
            ? $culprit['relative_path'].':'.($culprit['line'] ?? 0)
            : self::relativePath($e->getFile()).':'.$e->getLine();
        $message = preg_replace('/\b\d+\b/', '#', $e->getMessage());
        $message = preg_replace("/'[^']*'/", "'?'", (string) $message);

        return sha1(get_class($e).'|'.$location.'|'.$message);
    }

    public static function previousChain(Throwable $e): array
    {
        $chain = [];
        $previous = $e->getPrevious();
        while ($previous && count($chain) < 5) {
            $chain[] = [
                'exception_class' => get_class($previous),
                'message' => self::truncate($previous->getMessage() ?: '(no message)', 1000),
                'code' => $previous->getCode(),
                'file' => $previous->getFile(),
                'relative_file' => self::relativePath($previous->getFile()),
                'line' => $previous->getLine(),
            ];
            $previous = $previous->getPrevious();
        }

        return $chain;
    }

    public static function sanitizedUrl(Request $request): string
    {
        $query = http_build_query(self::sanitize($request->query()));
        $segments = explode('/', $request->path());
        foreach ($segments as $i => $segment) {
            $previous = strtolower($segments[$i - 1] ?? '');
            if (in_array($previous, ['reset-password', 'password', 'token', 'verify', 'signed'], true)
                || preg_match('/^[A-Za-z0-9_\-]{40,}$/', $segment) === 1) {
                $segments[$i] = '***redacted***';
            }
        }
        $url = rtrim($request->root(), '/').'/'.implode('/', $segments);

        return $url.($query !== '' ? '?'.$query : '');
    }

    public static function requestContext(Request $request): array
    {
        $userAgent = self::truncate((string) $request->userAgent(), 1024);

        return [
            'ip' => $request->ip(),
            'referer' => self::sanitizedReferer((string) $request->headers->get('referer', '')),
            'accept_language' => self::truncate((string) $request->headers->get('accept-language', ''), 255),
            'client' => self::clientInfo($userAgent, $request),
        ];
    }

    public static function routeContext(Request $request): ?array
    {
        try {
            $route = method_exists($request, 'route') ? $request->route() : null;
            if (! $route || ! is_object($route)) {
                return null;
            }
            $action = method_exists($route, 'getActionName') ? $route->getActionName() : null;
            $controller = null;
            if (is_string($action) && strpos($action, '@') !== false) {
                $controller = explode('@', $action)[0];
            } elseif (is_string($action) && $action !== 'Closure') {
                $controller = $action;
            }

            return [
                'name' => method_exists($route, 'getName') ? $route->getName() : null,
                'action' => $action,
                'controller' => $controller,
                'uri' => method_exists($route, 'uri') ? $route->uri() : null,
            ];
        } catch (Throwable $throwable) {
            return null;
        }
    }

    public static function userContext(Request $request): ?array
    {
        try {
            $user = method_exists($request, 'user') ? $request->user() : null;
            if (! $user) {
                return null;
            }
            $id = method_exists($user, 'getAuthIdentifier') ? $user->getAuthIdentifier() : ($user->id ?? null);
            $email = $user->email ?? null;

            return [
                'id' => is_scalar($id) ? $id : null,
                'email' => is_string($email) ? self::truncate($email, 255) : null,
            ];
        } catch (Throwable $throwable) {
            return null;
        }
    }

    /** Frames with in_app marking. All in-app frames kept; vendor frames capped. Order preserved. */
    public static function frames(Throwable $e): array
    {
        $maxFrames = max(10, min(200, (int) config('monitor.max_frames', 100)));
        $contextLimit = max(1, min(10, (int) config('monitor.source_context_frames', 5)));

        $raw = [[
            'file' => $e->getFile(), 'line' => $e->getLine(),
            'class' => get_class($e), 'function' => null, 'is_throw_site' => true,
        ]];
        foreach ($e->getTrace() as $frame) {
            $raw[] = [
                'file' => $frame['file'] ?? null, 'line' => $frame['line'] ?? null,
                'class' => $frame['class'] ?? null, 'function' => $frame['function'] ?? null,
                'is_throw_site' => false,
            ];
        }

        $keep = [];
        foreach ($raw as $index => $frame) {
            if (self::isInApp($frame['file'])) {
                $keep[$index] = true;
            }
        }
        foreach ($raw as $index => $frame) {
            if (count($keep) >= $maxFrames) {
                break;
            }
            $keep[$index] = true;
        }

        $frames = [];
        $contextGiven = 0;
        foreach ($raw as $index => $frame) {
            if (! isset($keep[$index])) {
                continue;
            }
            $inApp = self::isInApp($frame['file']);
            $context = null;
            if ($inApp && $contextGiven < $contextLimit) {
                $context = self::sourceContext($frame['file'], $frame['line']);
                if ($context !== null) {
                    $contextGiven++;
                }
            }
            $frames[] = [
                'file' => $frame['file'],
                'relative_path' => $frame['file'] ? self::relativePath($frame['file']) : null,
                'line' => $frame['line'],
                'class' => $frame['class'],
                'function' => $frame['function'],
                'in_app' => $inApp,
                'is_throw_site' => $frame['is_throw_site'],
                'context' => $context,
            ];
        }

        return $frames;
    }

    /** The one frame that matters: throw site if app code, else first in-app call site. */
    public static function culprit(Throwable $e, ?array $frames = null): ?array
    {
        $frames = $frames === null ? self::frames($e) : $frames;
        foreach ($frames as $frame) {
            if (! empty($frame['in_app'])) {
                return [
                    'file' => $frame['file'],
                    'relative_path' => $frame['relative_path'],
                    'line' => $frame['line'],
                    'class' => $frame['class'],
                    'function' => $frame['function'],
                    'is_throw_site' => ! empty($frame['is_throw_site']),
                    'context' => $frame['context'] ?? self::sourceContext($frame['file'], $frame['line']),
                ];
            }
        }
        $first = $frames[0] ?? null;

        return $first ? [
            'file' => $first['file'], 'relative_path' => $first['relative_path'],
            'line' => $first['line'], 'class' => $first['class'],
            'function' => $first['function'], 'is_throw_site' => true, 'context' => null,
        ] : null;
    }

    public static function isInApp(?string $file): bool
    {
        if (! $file) {
            return false;
        }
        $relative = self::relativePath($file);
        if ($relative === $file) {
            return false;
        }
        $relative = str_replace('\\', '/', (string) $relative);
        foreach (['vendor/', 'storage/', 'bootstrap/cache/'] as $excluded) {
            if (strpos($relative, $excluded) === 0) {
                return false;
            }
        }
        $packageDir = str_replace('\\', '/', dirname(__DIR__));
        if (strpos(str_replace('\\', '/', $file), $packageDir.'/') === 0) {
            return false;
        }

        return true;
    }

    public static function relativePath(?string $file): ?string
    {
        if (! $file) {
            return null;
        }
        $base = self::basePath();
        if ($base !== null) {
            $normalizedFile = str_replace('\\', '/', $file);
            $normalizedBase = rtrim(str_replace('\\', '/', $base), '/').'/';
            if (strpos($normalizedFile, $normalizedBase) === 0) {
                return substr($normalizedFile, strlen($normalizedBase));
            }
        }

        return $file;
    }

    public static function basePath(): ?string
    {
        try {
            if (function_exists('base_path')) {
                $base = base_path();

                return is_string($base) && $base !== '' ? $base : null;
            }
        } catch (Throwable $throwable) {
            return null;
        }

        return null;
    }

    private static function environment(): ?string
    {
        $env = config('monitor.environment') ?: config('app.env');

        return is_string($env) && $env !== '' ? $env : null;
    }

    private static function sanitizeTags(array $tags): array
    {
        $result = [];
        foreach (array_slice($tags, 0, 20, true) as $key => $value) {
            if (is_scalar($value) || $value === null) {
                $result[(string) $key] = is_string($value) ? self::truncate($value, 255) : $value;
            }
        }

        return $result;
    }

    private static function nowIso(): string
    {
        try {
            if (function_exists('now')) {
                return now()->toIso8601String();
            }
        } catch (Throwable $throwable) {
        }

        return date('c');
    }

    public static function sourceContext(?string $file, ?int $line): ?array
    {
        $radius = max(0, min(20, (int) config('monitor.source_context_lines', 15)));
        if ($radius === 0 || ! $file || ! $line || $line < 1 || ! self::isInApp($file)) {
            return null;
        }
        $realFile = realpath($file);
        if (! $realFile || ! is_file($realFile) || ! is_readable($realFile)
            || strtolower((string) pathinfo($realFile, PATHINFO_EXTENSION)) !== 'php') {
            return null;
        }
        $startLine = max(1, $line - $radius);
        try {
            $source = new SplFileObject($realFile, 'r');
            $pre = [];
            $focus = '';
            $post = [];
            for ($lineNumber = $startLine; $lineNumber <= $line + $radius; $lineNumber++) {
                $source->seek($lineNumber - 1);
                if ($source->eof()) {
                    break;
                }
                $sourceLine = self::truncate(rtrim((string) $source->current(), "\r\n"), 1000);
                $sourceLine = self::redactSourceLine($sourceLine === '' ? ' ' : $sourceLine);
                if ($lineNumber < $line) {
                    $pre[] = $sourceLine;
                } elseif ($lineNumber === $line) {
                    $focus = $sourceLine;
                } else {
                    $post[] = $sourceLine;
                }
            }

            return ['start_line' => $startLine, 'pre' => $pre, 'line' => $focus, 'post' => $post];
        } catch (Throwable $throwable) {
            return null;
        }
    }

    private static function redactSourceLine(string $line): string
    {
        $redacted = preg_replace('/((?:password|secret|token|api[_-]?key|private[_-]?key)\w*\s*(?:=>|=)\s*[\'"])[^\'"]*([\'"])/i', '$1***redacted***$2', $line);

        return is_string($redacted) ? $redacted : $line;
    }

    private static function clientInfo(string $userAgent, Request $request): array
    {
        $browser = null;
        $browserVersion = null;
        $browserPatterns = [
            'Edge' => '/Edg(?:A|iOS)?\/([\d.]+)/i',
            'Opera' => '/OPR\/([\d.]+)/i',
            'Chrome' => '/(?:Chrome|CriOS)\/([\d.]+)/i',
            'Firefox' => '/(?:Firefox|FxiOS)\/([\d.]+)/i',
            'Safari' => '/Version\/([\d.]+).*Safari/i',
        ];
        foreach ($browserPatterns as $name => $pattern) {
            if (preg_match($pattern, $userAgent, $matches) === 1) {
                $browser = $name;
                $browserVersion = $matches[1] ?? null;
                break;
            }
        }
        $platform = trim((string) $request->headers->get('sec-ch-ua-platform', ''), ' "');
        if ($platform === '') {
            if (preg_match('/Android/i', $userAgent) === 1) {
                $platform = 'Android';
            } elseif (preg_match('/iPhone|iPad|iPod/i', $userAgent) === 1) {
                $platform = 'iOS';
            } elseif (preg_match('/Windows/i', $userAgent) === 1) {
                $platform = 'Windows';
            } elseif (preg_match('/Macintosh|Mac OS X/i', $userAgent) === 1) {
                $platform = 'macOS';
            } elseif (preg_match('/Linux/i', $userAgent) === 1) {
                $platform = 'Linux';
            } else {
                $platform = null;
            }
        }
        $mobileHint = (string) $request->headers->get('sec-ch-ua-mobile', '');
        if (preg_match('/iPad|Tablet/i', $userAgent) === 1) {
            $deviceType = 'Tablet';
        } elseif ($mobileHint === '?1' || preg_match('/Mobile|iPhone|Android/i', $userAgent) === 1) {
            $deviceType = 'Mobile';
        } else {
            $deviceType = $userAgent !== '' ? 'Desktop' : null;
        }

        return [
            'browser' => $browser, 'browser_version' => $browserVersion,
            'platform' => $platform, 'device_type' => $deviceType,
            'user_agent' => $userAgent !== '' ? $userAgent : null,
        ];
    }

    private static function sanitizedReferer(string $referer): ?string
    {
        if ($referer === '') {
            return null;
        }
        $parts = parse_url($referer);
        if (! is_array($parts) || empty($parts['host'])) {
            return null;
        }
        $url = ($parts['scheme'] ?? 'https').'://'.$parts['host'];
        if (isset($parts['port'])) {
            $url .= ':'.$parts['port'];
        }

        return self::truncate($url.($parts['path'] ?? ''), 2048);
    }

    public static function truncate(string $value, int $length): string
    {
        if (strlen($value) <= $length) {
            return $value;
        }

        return function_exists('mb_strcut') ? mb_strcut($value, 0, $length, 'UTF-8') : substr($value, 0, $length);
    }
}
