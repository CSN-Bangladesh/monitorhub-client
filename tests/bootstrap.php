<?php

require __DIR__.'/../vendor/autoload.php';

$GLOBALS['monitor_config'] = [
    'monitor' => [
        'enabled' => true,
        'url' => 'https://monitor.example.com',
        'project_key' => 'test-key',
        'capture_mail' => true,
        'capture_access_logs' => true,
        'capture_query_issues' => true,
        'except_fields' => ['password', 'token', 'api_key', 'secret', '_token'],
        'except_paths' => ['up', 'health'],
        'source_context_lines' => 3,
        'source_context_frames' => 5,
        'max_frames' => 100,
        'max_response_length' => 2000,
        'environment' => 'testing',
        'release' => 'test-release',
    ],
    'app' => ['env' => 'testing'],
    'mail' => ['default' => 'smtp'],
];

if (! function_exists('config')) {
    function config($key = null, $default = null)
    {
        if ($key === null) {
            return $GLOBALS['monitor_config'];
        }
        $value = $GLOBALS['monitor_config'];
        foreach (explode('.', $key) as $segment) {
            if (! is_array($value) || ! array_key_exists($segment, $value)) {
                return $default;
            }
            $value = $value[$segment];
        }

        return $value;
    }
}

if (! function_exists('base_path')) {
    function base_path($path = '')
    {
        $base = dirname(__DIR__);

        return $path === '' ? $base : $base.'/'.$path;
    }
}

if (! function_exists('now')) {
    function now()
    {
        return \Carbon\Carbon::now();
    }
}

if (! function_exists('app')) {
    function app($abstract = null)
    {
        return new class
        {
            public function runningInConsole()
            {
                return true;
            }
        };
    }
}
