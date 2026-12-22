<?php

namespace App\Support;

use Illuminate\Support\Facades\Route;
use JeroenNoten\LaravelAdminLte\Helpers\MenuItemHelper;
use Throwable;

/**
 * Turns the sidebar menu (already filtered by AdminLTE for the signed-in
 * person's permissions) into the phone menu: a tree of sections and links for
 * the button grid, the Home button and the bar's shortcuts.
 */
class MobileMenu
{
    /**
     * @param  array<int, mixed>  $items  $adminlte->menu('sidebar')
     * @return array{tree: array, sections: array, links: array, home: ?array, shortcuts: array}
     */
    public static function build(array $items, ?array $preferences = null): array
    {
        $tree = self::nodes($items);
        $links = self::links($tree);
        $home = collect($tree)->first(fn ($node) => isset($node['href']));

        return [
            'tree' => $tree,
            'sections' => self::sections($tree),
            'links' => $links,
            'home' => $home,
            'shortcuts' => self::shortcuts($links, $preferences ?? config('mobile_menu.shortcuts', []), $home),
        ];
    }

    /** Sections (with at least one link inside) and links; headers and empty sections are left out. */
    private static function nodes(array $items, array $trail = []): array
    {
        $nodes = [];

        foreach ($items as $item) {
            if (! is_array($item) || MenuItemHelper::isHeader($item) || ! isset($item['text']) || ! MenuItemHelper::isAllowed($item)) {
                continue;
            }

            $text = trim(strip_tags((string) $item['text']));
            $node = [
                'text' => $text,
                'icon' => trim((string) ($item['icon'] ?? '')) ?: 'fas fa-circle',
                'active' => ! empty($item['active']),
                'trail' => implode(' › ', $trail),
            ];

            if (MenuItemHelper::isSubmenu($item)) {
                $children = self::nodes($item['submenu'], [...$trail, $text]);
                if (! $children) {
                    continue;
                }
                $node['id'] = 'mm-' . substr(md5(implode('|', [...$trail, $text])), 0, 10);
                $node['children'] = $children;

                // A section with one thing in it should not cost a tap on a
                // screen with a single button: open its only sub-section
                // directly, or make it the link itself (its page named below).
                if (count($children) === 1) {
                    $only = $children[0];
                    if (isset($only['children'])) {
                        $node['id'] = $only['id'];
                        $node['children'] = $only['children'];
                    } else {
                        unset($node['id'], $node['children']);
                        $node['href'] = $only['href'];
                        $node['target'] = $only['target'];
                        $node['active'] = $only['active'];
                        $node['sub'] = $only['sub'] ?? ($only['text'] !== $text ? $only['text'] : null);
                    }
                }
            } else {
                $href = (string) ($item['href'] ?? '');
                if ($href === '' || $href === '#') {
                    continue;
                }
                $node['href'] = $href;
                $node['target'] = $item['target'] ?? null;
                $node['sub'] = null;
            }

            $nodes[] = $node;
        }

        return $nodes;
    }

    private static function sections(array $nodes): array
    {
        $sections = [];
        foreach ($nodes as $node) {
            if (isset($node['children'])) {
                $sections[] = $node;
                array_push($sections, ...self::sections($node['children']));
            }
        }

        return $sections;
    }

    private static function links(array $nodes): array
    {
        $links = [];
        foreach ($nodes as $node) {
            isset($node['children']) ? array_push($links, ...self::links($node['children'])) : $links[] = $node;
        }

        return $links;
    }

    /** The first three preferred pages the person's menu has, never the Home page twice. */
    private static function shortcuts(array $links, array $preferences, ?array $home, int $max = 3): array
    {
        $byPath = [];
        foreach ($links as $link) {
            $byPath[self::path($link['href'])] ??= $link;
        }

        $taken = $home ? [self::path($home['href']) => true] : [];
        $shortcuts = [];

        foreach ($preferences as $preference) {
            $path = self::preferencePath($preference);
            if ($path === null || isset($taken[$path]) || ! isset($byPath[$path])) {
                continue;
            }
            $taken[$path] = true;
            $shortcuts[] = ['label' => $preference['label'] ?? $byPath[$path]['text']] + $byPath[$path];

            if (count($shortcuts) === $max) {
                break;
            }
        }

        return $shortcuts;
    }

    private static function preferencePath(array $preference): ?string
    {
        try {
            if (isset($preference['route'])) {
                return Route::has($preference['route']) ? self::path(route($preference['route'])) : null;
            }

            return isset($preference['url']) ? self::path(url($preference['url'])) : null;
        } catch (Throwable) {
            return null; // a route that needs parameters
        }
    }

    private static function path(string $href): string
    {
        return '/' . trim((string) parse_url($href, PHP_URL_PATH), '/');
    }
}
