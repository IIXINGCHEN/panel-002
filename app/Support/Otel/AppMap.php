<?php

namespace App\Support\Otel;

use App\Models\OtelCall;
use App\Models\OtelRequest;
use App\Models\Workspace;
use App\Support\Deploys\AppReleases;
use App\Support\Explore\Window;

/**
 * Which apps call which, and the databases and services they lean on, from
 * the count of every request and call.
 *
 * @phpstan-type Node array{id: string, name: string, kind: string, calls: int, errors: int, p95: float|null}
 * @phpstan-type Link array{from: string, to: string, calls: int, errors: int, p50: float|null, p95: float|null}
 */
final class AppMap
{
    private const int LINKS = 60;

    private const string STEPS = 'sum(b1) as b1, sum(b2) as b2, sum(b3) as b3, sum(b4) as b4, sum(b5) as b5, sum(b6) as b6, sum(b7) as b7, sum(b8) as b8, sum(b9) as b9, sum(b10) as b10, sum(b11) as b11, sum(b12) as b12';

    /** @return array{nodes: list<Node>, links: list<Link>, more: int} */
    public static function of(Workspace $workspace, Window $window, ?string $app): array
    {
        $buckets = TraceIngest::buckets();
        $apps = OtelRequest::query()->where('workspace_id', $workspace->id)->where('at', '>=', $window->from)->where('at', '<', $window->to)
            ->selectRaw('service, sum(requests) as n, sum(errors) as failed, '.self::STEPS)->groupBy('service')->get()->keyBy('service');
        $calls = OtelCall::query()->where('workspace_id', $workspace->id)->where('at', '>=', $window->from)->where('at', '<', $window->to)
            ->selectRaw('service, kind, target, sum(calls) as n, sum(errors) as failed, '.self::STEPS)->groupBy('service', 'kind', 'target')->get();

        // An app that only calls out, a worker say, is an app all the same.
        $names = [];
        foreach ([...$apps->keys(), ...$calls->pluck('service')->unique()] as $name) {
            $names[mb_strtolower((string) $name)] = (string) $name;
        }

        $links = [];
        foreach ($calls as $call) {
            $to = $call->kind === 'database' ? null : self::app($call->target, $names);
            if ($to === $call->service) {
                continue;
            }
            $key = $to !== null ? 'app:'.$to : $call->kind.':'.$call->target;
            if ($app !== null && $call->service !== $app && $to !== $app) {
                continue;
            }
            $link = $links["{$call->service}\0{$key}"] ??= ['from' => 'app:'.$call->service, 'to' => $key, 'name' => $to ?? $call->target, 'kind' => $to !== null ? 'app' : $call->kind, 'calls' => 0, 'errors' => 0, 'steps' => array_fill(0, count($buckets), 0)];
            $links["{$call->service}\0{$key}"] = [...$link,
                'calls' => $link['calls'] + (int) $call->getAttribute('n'),
                'errors' => $link['errors'] + (int) $call->getAttribute('failed'),
                'steps' => array_map(fn (int $sum, string $column) => $sum + (int) $call->getAttribute($column), $link['steps'], $buckets),
            ];
        }
        usort($links, fn (array $a, array $b) => $b['calls'] <=> $a['calls']);
        $drawn = array_slice($links, 0, self::LINKS);

        $nodes = [];
        foreach ($app === null ? array_values($names) : [$app] as $name) {
            $nodes['app:'.$name] = self::node('app:'.$name, $name, 'app');
        }
        foreach ($drawn as $link) {
            $nodes[$link['from']] ??= self::node($link['from'], substr($link['from'], 4), 'app');
            $nodes[$link['to']] ??= self::node($link['to'], $link['name'], $link['kind']);
        }
        foreach ($nodes as $id => $node) {
            // An app whose own requests aren't counted still answers the ones made to it.
            $row = $node['kind'] === 'app' ? $apps->get($node['name']) : null;
            if ($row !== null) {
                $nodes[$id] = [...$node, 'calls' => (int) $row->getAttribute('n'), 'errors' => (int) $row->getAttribute('failed'),
                    'p95' => TraceReport::percentile(array_map(fn (string $column) => (int) $row->getAttribute($column), $buckets), .95)];

                continue;
            }
            $into = array_filter($drawn, fn (array $link) => $link['to'] === $id);
            $nodes[$id] = [...$node, 'calls' => array_sum(array_column($into, 'calls')), 'errors' => array_sum(array_column($into, 'errors')),
                'p95' => TraceReport::percentile(self::together(array_column($into, 'steps'), count($buckets)), .95)];
        }

        return [
            'nodes' => array_values($nodes),
            'links' => array_map(fn (array $link) => ['from' => $link['from'], 'to' => $link['to'], 'calls' => $link['calls'], 'errors' => $link['errors'],
                'p50' => TraceReport::percentile($link['steps'], .5), 'p95' => TraceReport::percentile($link['steps'], .95)], $drawn),
            'more' => count($links) - count($drawn),
        ];
    }

    /** @return Node */
    private static function node(string $id, string $name, string $kind): array
    {
        return ['id' => $id, 'name' => $name, 'kind' => $kind, 'calls' => 0, 'errors' => 0, 'p95' => null];
    }

    /**
     * @param  array<int, list<int>>  $lists
     * @return list<int>
     */
    private static function together(array $lists, int $long): array
    {
        $sums = array_fill(0, $long, 0);
        foreach ($lists as $list) {
            foreach ($list as $i => $count) {
                $sums[$i] += $count;
            }
        }

        return array_values($sums);
    }

    /**
     * The app an address belongs to: apps on one machine call each other by
     * the name of the container.
     *
     * @param  array<string, string>  $names
     */
    private static function app(string $target, array $names): ?string
    {
        $host = (string) preg_replace('/:\d+$/', '', mb_strtolower($target));
        $short = (string) preg_replace('/\.(internal|local|svc|docker)$/', '', $host);
        foreach ([$host, $short, AppReleases::parse($short)['app'] ?? '', (string) preg_replace('/^serveros-/', '', $short)] as $name) {
            if (isset($names[$name])) {
                return $names[$name];
            }
        }

        return null;
    }
}
