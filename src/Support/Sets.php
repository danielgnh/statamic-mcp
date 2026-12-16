<?php

namespace Danielgnh\StatamicMcp\Support;

use Danielgnh\StatamicMcp\Tools\ToolException;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Statamic\Fields\Field;
use Statamic\Fields\Fields;
use Statamic\Fieldtypes\Bard;
use Statamic\Fieldtypes\Grid;
use Statamic\Fieldtypes\Group;
use Statamic\Fieldtypes\Replicator;
use Statamic\Fieldtypes\RowId;
use Stringable;

class Sets
{
    /**
     * @return list<array{handle: string, display: ?string, group: ?string, instructions: ?string, hidden: bool, fields: Fields}>
     */
    public static function of(Field $field): array
    {
        $fieldtype = $field->fieldtype();
        $config = $field->get('sets');

        if (! $fieldtype instanceof Replicator || blank($config) || ! is_array($config)) {
            return [];
        }

        $legacy = ! Arr::has(Arr::first($config), 'sets');
        $groups = $legacy ? [['sets' => $config]] : $config;

        $sets = [];

        foreach ($groups as $groupHandle => $group) {
            foreach (Arr::wrap(data_get($group, 'sets')) as $handle => $set) {
                $sets[] = [
                    'handle' => (string) $handle,
                    'display' => data_get($set, 'display'),
                    'group' => $legacy ? null : (data_get($group, 'display') ?: Str::headline((string) $groupHandle)),
                    'instructions' => data_get($set, 'instructions'),
                    'hidden' => (bool) data_get($set, 'hide', false),
                    'fields' => $fieldtype->fields($handle),
                ];
            }
        }

        return $sets;
    }

    public static function addressable(?Field $field): bool
    {
        $fieldtype = $field?->fieldtype();

        return ($fieldtype instanceof Replicator || $fieldtype instanceof Grid) && ! $fieldtype instanceof Bard;
    }

    /**
     * A Bard field with sets, whose sets are addressed by the id in their
     * node's attrs. Kept apart from addressable(): a list sent to a Bard
     * field is its whole document, never a list of sets to merge.
     */
    public static function bard(?Field $field): bool
    {
        return $field?->fieldtype() instanceof Bard && filled($field->get('sets'));
    }

    /**
     * An object keyed by set id. A ProseMirror document or node sent whole,
     * {"type": "doc", ...}, carries its type as a string and is left to the
     * field's shape check.
     */
    public static function isSetPatchMap(mixed $patch): bool
    {
        return is_array($patch) && $patch !== [] && ! array_is_list($patch)
            && ! is_string($patch['type'] ?? null);
    }

    /**
     * @param  array<int, mixed>  $nodes
     * @return array<array-key, list<int>>
     */
    public static function bardPositionsById(array $nodes): array
    {
        return self::positionsById(
            array_map(fn (mixed $node) => is_array($node) && ($node['type'] ?? null) === 'set' ? $node : null, $nodes),
            'attrs.id',
        );
    }

    /**
     * Where the sets nested inside these sets that carry this id are: each
     * route is the ids and field handles from one of these sets down to the
     * set itself, the path a patch takes to reach it. A set without an id,
     * a Group, whose patch replaces it whole, and data the blueprint no
     * longer describes cannot be passed through: the routes below them are
     * not reachable, but still count, so that an id is never taken as unique
     * by mistake.
     *
     * @param  array<int, mixed>  $sets
     * @return list<array{steps: list<string>, reachable: bool}>
     */
    public static function nestedRoutes(Field $field, array $sets, string $id): array
    {
        $bard = self::bard($field);
        $routes = [];

        foreach ($sets as $set) {
            if (! is_array($set) || ($bard && ($set['type'] ?? null) !== 'set')) {
                continue;
            }

            $values = $bard ? data_get($set, 'attrs.values') : $set;
            $setId = data_get($set, $bard ? 'attrs.id' : self::idHandle());

            if (! is_array($values)) {
                continue;
            }

            $passable = is_scalar($setId) && ! in_array((string) $setId, ['', '0'], true);
            $step = $passable ? (string) $setId : '(a set without an id)';

            foreach (self::routesIn(self::fieldsOf($field, $values), $values, $id) as $route) {
                $routes[] = ['steps' => [$step, ...$route['steps']], 'reachable' => $passable && $route['reachable']];
            }
        }

        return $routes;
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return list<array{steps: list<string>, reachable: bool}>
     */
    private static function routesIn(Fields $fields, array $values, string $id): array
    {
        $routes = [];

        foreach ($fields->all() as $handle => $child) {
            $children = $values[$handle] ?? null;
            $fieldtype = $child->fieldtype();

            if ($fieldtype instanceof Group && is_array($children)) {
                foreach (self::routesIn($fieldtype->fields(), $children, $id) as $route) {
                    $routes[] = ['steps' => [(string) $handle, ...$route['steps']], 'reachable' => false];
                }

                continue;
            }

            if (! is_array($children)) {
                continue;
            }

            if (! array_is_list($children) || ! self::addressable($child) && ! self::bard($child)) {
                foreach (self::strayRoutes($children, $id) as $steps) {
                    $routes[] = ['steps' => [(string) $handle, ...$steps], 'reachable' => false];
                }

                continue;
            }

            $positions = self::bard($child) ? self::bardPositionsById($children) : self::positionsById($children, self::idHandle());

            foreach ($positions[$id] ?? [] as $ignored) {
                $routes[] = ['steps' => [(string) $handle, $id], 'reachable' => true];
            }

            foreach (self::nestedRoutes($child, $children, $id) as $route) {
                $routes[] = ['steps' => [(string) $handle, ...$route['steps']], 'reachable' => $route['reachable']];
            }
        }

        foreach ($values as $handle => $value) {
            if (is_array($value) && ! $fields->has((string) $handle)) {
                foreach (self::strayRoutes($value, $id) as $steps) {
                    $routes[] = ['steps' => [(string) $handle, ...$steps], 'reachable' => false];
                }
            }
        }

        return $routes;
    }

    /**
     * Where the sets that carry this id are in data no field describes as
     * sets: a set whose type or field the blueprint has since dropped or
     * changed. Sets and rows are always items of a list, so an object that
     * merely has an id, such as a node's attrs, is not taken for one.
     *
     * @param  array<array-key, mixed>  $data
     * @return list<list<string>>
     */
    private static function strayRoutes(array $data, string $id): array
    {
        $routes = [];
        $list = array_is_list($data);

        foreach ($data as $key => $node) {
            if (! is_array($node)) {
                continue;
            }

            $bardSet = ($node['type'] ?? null) === 'set' && is_array($node['attrs'] ?? null);
            $nodeId = ! $list ? null : ($bardSet ? ($node['attrs']['id'] ?? null) : ($node[self::idHandle()] ?? null));
            $inner = $bardSet ? ($node['attrs']['values'] ?? null) : $node;
            $step = is_scalar($nodeId) ? (string) $nodeId : (string) $key;

            if ($step === $id && is_scalar($nodeId)) {
                $routes[] = [$id];
            }

            foreach (is_array($inner) ? self::strayRoutes($inner, $id) : [] as $steps) {
                $routes[] = [$step, ...$steps];
            }
        }

        return $routes;
    }

    public static function indexed(Field $field): bool
    {
        return self::addressable($field) && ! $field->fieldtype() instanceof Grid;
    }

    public static function idHandle(): string
    {
        return app(RowId::class)->handle();
    }

    public static function noun(Field $field): string
    {
        return $field->fieldtype() instanceof Grid ? 'row' : 'set';
    }

    /**
     * @return list<string>
     */
    public static function reservedKeys(Field $field): array
    {
        return $field->fieldtype() instanceof Grid
            ? [self::idHandle()]
            : ['type', 'enabled', self::idHandle()];
    }

    /**
     * @param  array<string, mixed>  $set
     */
    public static function fieldsOf(Field $field, array $set): Fields
    {
        $fieldtype = $field->fieldtype();

        return $fieldtype instanceof Replicator
            ? $fieldtype->fields(is_scalar($type = data_get($set, 'type')) ? (string) $type : '')
            : $fieldtype->fields();
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    public static function withoutUnaddressableIds(Fields $fields, array $data): array
    {
        foreach ($data as $handle => $value) {
            $field = $fields->get((string) $handle);

            if (self::addressable($field) && is_array($value) && array_is_list($value)) {
                $data[$handle] = self::withoutUnaddressableIdsAt($field, $value, array_keys($value));
            } elseif (is_array($value) && ($group = $field?->fieldtype()) instanceof Group) {
                $data[$handle] = self::withoutUnaddressableIds($group->fields(), $value);
            }
        }

        return $data;
    }

    /**
     * @param  list<mixed>  $sets
     * @param  list<int>  $new
     * @return list<mixed>
     */
    public static function withoutUnaddressableIdsAt(Field $field, array $sets, array $new): array
    {
        $idHandle = self::idHandle();
        $sent = [];

        foreach ($new as $position) {
            if (is_array($sets[$position]) && is_scalar($id = $sets[$position][$idHandle] ?? null)) {
                $sent[(string) $id] = ($sent[(string) $id] ?? 0) + 1;
            }
        }

        foreach ($new as $position) {
            if (! is_array($set = $sets[$position])) {
                continue;
            }

            $id = $set[$idHandle] ?? null;

            if (! is_scalar($id) || in_array((string) $id, ['', '0'], true) || $sent[(string) $id] > 1) {
                unset($set[$idHandle]);
            }

            $sets[$position] = self::withoutUnaddressableIds(self::fieldsOf($field, $set), $set);
        }

        return $sets;
    }

    /**
     * @param  array<int, mixed>  $sets
     * @param  array<array-key, list<int>>  $positions
     */
    public static function find(Field $field, array $sets, array $positions, string $id, string $path): int
    {
        $noun = self::noun($field);

        if ($id === '') {
            throw new ToolException(sprintf('pass %s.<id> with a %s id — the index of %s lists them', $path, $noun, $path));
        }

        if ($id === '0') {
            throw new ToolException(sprintf("the %s id 0 can't be addressed, PHP reads it as a list index — fetch or send the whole %s", $noun, $path));
        }

        $matches = $positions[$id] ?? [];

        if (count($matches) > 1) {
            throw new ToolException(sprintf("id '%s' is shared by %d %ss in %s — fetch or send the whole field", $id, count($matches), $noun, $path));
        }

        return $matches[0] ?? throw self::unknown($field, $sets, $id, $path);
    }

    /**
     * @param  array<int, mixed>  $sets
     * @return array<array-key, list<int>>
     */
    public static function positionsById(array $sets, string $key): array
    {
        $positions = [];

        foreach ($sets as $position => $set) {
            $id = is_array($set) ? data_get($set, $key) : null;
            $id = is_scalar($id) || $id instanceof Stringable ? (string) $id : '';

            if ($id !== '') {
                $positions[$id][] = $position;
            }
        }

        return $positions;
    }

    /**
     * @param  array<array-key, mixed>  $sets
     */
    public static function unknown(Field $field, array $sets, string $id, string $path): ToolException
    {
        $noun = self::noun($field);
        $idHandle = self::idHandle();

        $bard = self::bard($field);
        $idKey = $bard ? 'attrs.id' : $idHandle;
        $typeKey = $bard ? 'attrs.values.type' : 'type';

        $known = collect($sets)
            ->filter(fn ($set) => (! $bard || data_get($set, 'type') === 'set') && filled(data_get($set, $idKey)))
            ->map(fn ($set) => is_string($type = data_get($set, $typeKey))
                ? sprintf('%s (%s)', data_get($set, $idKey), $type)
                : (string) data_get($set, $idKey))
            ->implode(', ');

        return new ToolException($known === ''
            ? sprintf("no %s with id '%s' in %s — it has no %ss with an id; fetch or send the whole field", $noun, $id, $path, $noun)
            : sprintf("no %s with id '%s' in %s — existing %ss: %s", $noun, $id, $path, $noun, $known));
    }
}
