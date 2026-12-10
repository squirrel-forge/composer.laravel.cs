<?php

namespace SquirrelForge\Laravel\CoreSupport;

use Closure;
use Composer\InstalledVersions;
use League\Uri\Http as HttpUri;
use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use RuntimeException;
use Throwable;

/** @type string Package version. */
const VERSION = '0.39.1';

/** @type int Context callback options. */
const CALLBACK_RUN_CLOSURE = 1 << 0;
const CALLBACK_BIND_CLOSURE = 1 << 1;
const CALLBACK_CLOSURE = CALLBACK_RUN_CLOSURE | CALLBACK_BIND_CLOSURE;
const CALLBACK_RUN_OBJECT = 1 << 2;
const CALLBACK_RUN_GLOBAL = 1 << 3;
const CALLBACK_STRICT = 1 << 4;
const CALLBACK_RUN_ALL = CALLBACK_RUN_CLOSURE | CALLBACK_RUN_OBJECT | CALLBACK_RUN_GLOBAL;
const CALLBACK_ALL = CALLBACK_RUN_ALL | CALLBACK_BIND_CLOSURE | CALLBACK_STRICT;

if (!function_exists(__NAMESPACE__ . '\\clientIp')) {

    /**
     * Get actual client ip
     * @param null|Request $request
     * @return string
     * @throws \RuntimeException
     */
    function clientIp(?Request $request = null): string
    {
        // Get ip from env values
        $names = config('sqf-cs.debug.env');
        if (isset($names) && is_array($names)) {
            foreach ($names as $name) {
                if (!empty($_SERVER[$name])) return $_SERVER[$name];
            }
        }

        // Get request if missing
        if (!isset($request)) $request = request();

        // Return request ip
        $ip = $request->ip();
        if (empty($ip)) throw new RuntimeException('Invalid IP address');
        return $ip;
    }
}

if (!function_exists(__NAMESPACE__ . '\\requireStorageFolderStructure')) {

    /**
     * Ensure storage dir has the appropriate structure
     * @param string $path
     * @param int $mask
     * @param array|null $dirs
     * @return void
     */
    function requireStorageFolderStructure(string $path, int $mask = 022, ?array $dirs = null): void
    {
        $path = rtrim($path, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        $dirs = $dirs ?? [
            ['app'],
            ['app', 'private'],
            ['app', 'public'],
            ['framework'],
            ['framework', 'cache'],
            ['framework', 'sessions'],
            ['framework', 'testing'],
            ['framework', 'views'],
            ['logs'],
        ];
        $previous = umask($mask);
        try {
            foreach ($dirs as $dir) {
                $required = $path . implode(DIRECTORY_SEPARATOR, $dir);
                if (!is_dir($required)) mkdir($required);
            }
        } finally {
            umask($previous);
        }
    }
}

if (!function_exists(__NAMESPACE__ . '\\joinAndResolvePaths')) {
    function joinAndResolvePaths(string ...$paths): string
    {
        if (empty($paths)) return '';
        $joined = implode(DIRECTORY_SEPARATOR, $paths);
        if ($joined === DIRECTORY_SEPARATOR) return DIRECTORY_SEPARATOR;

        // Maintain first and last separator state
        $root = $joined[0] === DIRECTORY_SEPARATOR;
        $trailing = $joined[mb_strlen($joined) - 1] === DIRECTORY_SEPARATOR;

        $resolved = [];
        $segments = explode(DIRECTORY_SEPARATOR, $joined);
        foreach ($segments as $segment) {
            $append = true;

            // Empty or current path segments can be ignored
            if ((empty($segment) && $segment !== '0') || $segment === '.') continue;

            // Parent path segments need to be resolved
            if ($segment === '..') {

                // It's the first segment
                if (empty($resolved)) {

                    // We want to keep this segment, but the path cannot be a root path.
                    if ($root) $root = false;

                    // It's not the first and our previous segment is not a parent path segment.
                } else if ($resolved[count($resolved) - 1] !== '..') {

                    // Remove the previous segment.
                    array_pop($resolved);

                    // And here we do not wish to add the parent path segment since we resolved it.
                    $append = false;
                }
            }

            // Only append segment if required
            if ($append) $resolved[] = $segment;
        }
        return ($root ? DIRECTORY_SEPARATOR : '') .
            implode(DIRECTORY_SEPARATOR, $resolved) .
            ($trailing ? DIRECTORY_SEPARATOR : '');
    }
}

if (!function_exists(__NAMESPACE__ . '\\getPackageVersion')) {

    /**
     * Get composer package version
     * @param string $name
     * @param string $vendor
     * @param string|null $root
     * @return string|null
     */
    function getPackageVersion(string $name, string $vendor, ?string $root = null): ?string
    {
        $package = $vendor . '/' . $name;
        return InstalledVersions::isInstalled($package)
            ? InstalledVersions::getPrettyVersion($package)
            : null;
    }
}

if (!function_exists(__NAMESPACE__ . '\\getHealthRouteHandler')) {

    /**
     * Get health route handler
     * @param string|null $template
     * @param array|null $jsonUp
     * @param array|null $jsonDown
     * @return Closure
     */
    function getHealthRouteHandler(?string $template = null, ?array $jsonUp = null, ?array $jsonDown = null): Closure
    {
        /**
         * Handle health route request
         * @param Request $request
         * @return mixed|string|\Illuminate\Contracts\Routing\ResponseFactory|\Illuminate\Http\JsonResponse|\Illuminate\Http\Response
         */
        return function (Request $request) use ($template, $jsonUp, $jsonDown): mixed
        {
            $exception = null;

            try {
                Event::dispatch(new DiagnosingHealth);
            } catch (\Throwable $e) {
                if (app()->hasDebugModeEnabled()) {
                    throw $e;
                }

                report($e);

                $exception = $e->getMessage();
            }

            $status = $exception ? 500 : 200;

            if ($request->expectsJson()) {
                if ($exception) {
                    $response = $jsonDown ?? ['status' => 'down'];
                } else {
                    $response = $jsonUp ?? ['status' => 'up'];
                }
                return response()->json($response, $status);
            }

            return response(view($template ?? 'sqf-cs::health-up', [
                'exception' => $exception,
            ]), status: $status);
        };
    }
}

if (!function_exists(__NAMESPACE__ . '\\sqfAsset')) {

    /**
     * Resolve laravel asset
     * @param string $path
     * @param bool $pathOnly
     * @param bool $cache
     * @param bool|null $secure
     * @return string
     */
    function sqfAsset(string $path, bool $pathOnly = true, bool $cache = true, ?bool $secure = null ): string
    {
        // Parse the default asset url result
        $asset = asset($path, $secure);
        $url = HttpUri::new($asset);

        // Remove all parts we do not want for the path only option
        $unset = config('sqf-cs.assets.unset');
        if ($pathOnly && !empty($unset)) {
            foreach ($unset as $key) {
                $method = 'with' . ucfirst($key);
                $arg = $key === 'port' ? null : '';
                if (!method_exists($url, $method)) continue;
                $url = $url->{$method}($arg);
            }
        }

        // Append query caching value if configured
        $cacheValue = config('sqf-cs.assets.cache.value');
        if ($cache && !empty($cacheValue)) {
            $query = [];
            if (!empty($url->getQuery())) parse_str($url->getQuery(), $query);
            $cacheName = config('sqf-cs.assets.cache.name');
            $query[!empty($cacheName) ? $cacheName : $cacheValue] = $cacheValue ?? '';
            $url = $url->withQuery(http_build_query($query));
        }

        // Return updated url
        return (string)$url;
    }
}

if (!function_exists(__NAMESPACE__ . '\\runContextCallback')) {

    /**
     * Run contextualized dynamic callback
     * @param string|array|Closure $callback
     * @param array $params
     * @param object|null $newThis
     * @param null|string|object $scope
     * @param int $options
     * @return mixed
     */
    function runContextCallback(
        string|array|Closure $callback,
        array $params = [],
        ?object $newThis = null,
        null|string|object $scope = null,
        int $options = CALLBACK_ALL,
    ): mixed
    {
        $strict = ($options & CALLBACK_STRICT) === CALLBACK_STRICT;
        if (is_string($callback)
            && ($options & CALLBACK_RUN_GLOBAL) === CALLBACK_RUN_GLOBAL
            && (!$strict || function_exists($callback))
        ) {
            return call_user_func_array($callback, $params);
        }
        if (is_array($callback)
            && ($options & CALLBACK_RUN_OBJECT) === CALLBACK_RUN_OBJECT
            && (!$strict || method_exists(...$callback))
        ) {
            return call_user_func_array($callback, $params);
        }
        if ($callback instanceof Closure && ($options & CALLBACK_RUN_CLOSURE) === CALLBACK_RUN_CLOSURE) {
            if ((isset($newThis) || isset($scope)) && ($options & CALLBACK_BIND_CLOSURE) === CALLBACK_BIND_CLOSURE) {
                try {
                    $callback = $callback->bindTo($newThis, $scope) ?? throw new RuntimeException;
                } catch (Throwable) {
                    $callback = $callback->bindTo(null, $scope);
                }
            }
            return $callback(...$params);
        }
        return null;
    }
}
