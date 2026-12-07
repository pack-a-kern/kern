<?php

declare(strict_types=1);

namespace App\Companies;

use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Kern\Companies\Http\CompaniesRoutes;
use ReflectionClass;
use ReflectionMethod;

/**
 * The API read with a key, described from the code that serves it — never a page written beside it that drifts.
 *
 * Every route whose middleware begins with {@see CompaniesRoutes::API_KEY_MIDDLEWARE} is listed with its method, its
 * address and the pattern each path parameter must match; what it does, and the query parameters it reads (named
 * in backticks), come from its controller method's docblock. Grouped by controller, each group described by the
 * controller's own docblock. A route added, removed or redescribed shows here at the next load.
 */
final readonly class KeyApiReference
{
    public function __construct(private Router $router)
    {
    }

    /**
     * @return list<array{title: string, description: string, endpoints: list<array{method: string, path: string, description: string, path_parameters: list<array{name: string, pattern: string|null}>, query_parameters: list<string>}>}>
     */
    public function groups(): array
    {
        $groups = [];

        foreach ($this->router->getRoutes()->getRoutes() as $route) {
            if (! self::keyed($route)) {
                continue;
            }

            [$class, $method] = self::action($route);
            $key = $class ?? 'other';
            $groups[$key] ??= [
                'title' => $class === null ? 'Other' : self::title($class),
                'description' => $class === null ? '' : self::summary((string) (new ReflectionClass($class))->getDocComment()),
                'endpoints' => [],
            ];
            $doc = $class === null ? '' : (string) (new ReflectionMethod($class, $method))->getDocComment();
            $parameters = array_values($route->parameterNames());

            $groups[$key]['endpoints'][] = [
                'method' => implode(' ', array_values(array_diff($route->methods(), ['HEAD']))),
                'path' => '/' . $route->uri(),
                'description' => self::summary($doc),
                'path_parameters' => array_map(
                    static fn (string $name): array => ['name' => $name, 'pattern' => self::pattern($route, $name)],
                    $parameters,
                ),
                'query_parameters' => self::queryParameters($doc, $parameters),
            ];
        }

        foreach ($groups as &$group) {
            usort($group['endpoints'], static fn (array $a, array $b): int => [$a['path'], $a['method']] <=> [$b['path'], $b['method']]);
        }
        unset($group);

        return array_values($groups);
    }

    /** The routes mounted behind the key middleware, in its order — the same test the route guard uses. */
    public static function keyed(Route $route): bool
    {
        $middleware = $route->gatherMiddleware();

        return array_slice($middleware, 0, count(CompaniesRoutes::API_KEY_MIDDLEWARE)) === CompaniesRoutes::API_KEY_MIDDLEWARE;
    }

    /** The pattern a path parameter must match, where the route sets one. */
    private static function pattern(Route $route, string $name): ?string
    {
        $pattern = $route->wheres[$name] ?? null;

        return is_string($pattern) ? $pattern : null;
    }

    /** @return array{0: class-string|null, 1: string} */
    private static function action(Route $route): array
    {
        $uses = $route->getAction('uses');

        if (! is_string($uses) || ! str_contains($uses, '@')) {
            return [null, ''];
        }

        [$class, $method] = explode('@', $uses, 2);

        return class_exists($class) ? [$class, $method] : [null, ''];
    }

    /** `ProcurementController` → `Procurement`, `CourtCaseController` → `Court case`. */
    private static function title(string $class): string
    {
        $short = preg_replace('/Controller$/', '', substr($class, (int) strrpos($class, '\\') + 1)) ?? $class;

        return ucfirst(strtolower(trim((string) preg_replace('/(?<!^)([A-Z])/', ' $1', $short))));
    }

    /**
     * A docblock's prose: its comment marks, its `@` tags and `{@see …}` links taken out, lines joined, paragraphs
     * kept.
     */
    private static function summary(string $doc): string
    {
        $lines = array_map(
            static fn (string $line): string => trim((string) preg_replace(['#^\s*/?\*+/?\s?#', '#\s*\*/\s*$#'], '', $line)),
            explode("\n", $doc),
        );
        $prose = [];

        foreach ($lines as $line) {
            if (str_starts_with($line, '@')) {
                break;
            }

            $prose[] = $line;
        }

        // A `{@see …}` names a class of ours, of no use to whoever reads an API, so it goes, with the brackets
        // it leaves empty.
        $text = (string) preg_replace(['/\{@see\s+[^}]*\}/', '/\s*\(\s*\)/'], '', implode("\n", $prose));
        $paragraphs = array_filter(array_map(
            static fn (string $paragraph): string => trim((string) preg_replace('/\s+/', ' ', $paragraph)),
            preg_split('/\n\s*\n/', trim($text)) ?: [],
        ), static fn (string $paragraph): bool => $paragraph !== '');

        return implode("\n\n", $paragraphs);
    }

    /**
     * The query parameters a method's docblock names: each lower-case word in backticks that is not one of the
     * route's own path parameters.
     *
     * @param  list<string>  $pathParameters
     * @return list<string>
     */
    private static function queryParameters(string $doc, array $pathParameters): array
    {
        preg_match_all('/`([a-z][a-z_]*)`/', $doc, $matches);

        return array_values(array_unique(array_diff($matches[1], $pathParameters)));
    }
}
