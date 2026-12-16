<?php

namespace Danielgnh\StatamicMcp\Tools\Concerns;

use Danielgnh\StatamicMcp\Support\Sets;
use Danielgnh\StatamicMcp\Tools\ToolException;
use Illuminate\Support\Str;
use JsonSerializable;
use Statamic\Fields\Blueprint;
use Statamic\Fields\Field;
use Statamic\Fieldtypes\Grid;

trait SelectsFields
{
    private const int PREVIEW_THRESHOLD = 500;

    private const int PREVIEW_LENGTH = 300;

    private const int LARGE_VALUE_THRESHOLD = 4096;

    private const int SET_PREVIEW_LENGTH = 60;

    /**
     * @param  list<string>  $requested
     * @param  list<array-key>  $stored
     * @return array{0: list<string>, 1: array<string, list<string>>} the handles, and the selected set ids by handle
     */
    private function parseFieldSelection(array $requested, Blueprint $blueprint, array $stored = []): array
    {
        $handles = [];
        $sets = [];

        foreach ($requested as $selector) {
            $handle = Str::before($selector, '.');

            $handles[] = $handle;

            if (str_contains($selector, '.')) {
                $sets[$handle][] = Str::after($selector, '.');
            }
        }

        $handles = array_values(array_unique($handles));

        $this->assertKnownFields($handles, $blueprint, $stored);

        foreach ($sets as $handle => $ids) {
            if (in_array($handle, $requested, true)) {
                throw new ToolException("fields lists both {$handle} and {$handle}.{$ids[0]} — pass the handle for the whole field, or handle.id for single sets");
            }

            $field = $blueprint->field($handle);

            if (! Sets::addressable($field)) {
                throw new ToolException($field?->type() === 'bard'
                    ? sprintf('%s.%s selects a set by id, but Bard sets live inside the Bard value and can\'t be addressed that way — fetch the whole field with fields: ["%s"]', $handle, $ids[0], $handle)
                    : sprintf('%s.%s selects a set by id, which only Replicator and Grid fields have — %s is a %s field', $handle, $ids[0], $handle, $field?->type()));
            }
        }

        return [$handles, $sets];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, list<string>>  $selectedSets
     * @return array<string, mixed>
     */
    private function withSelectedSets(array $data, array $selectedSets, Blueprint $blueprint): array
    {
        foreach ($selectedSets as $handle => $ids) {
            $field = $blueprint->field($handle);
            $sets = $this->decoded($data[$handle] ?? []);
            $byId = Sets::positionsById($sets, Sets::idHandle());

            $data[$handle] = collect($ids)
                ->mapWithKeys(fn (string $id) => [$id => $sets[Sets::find($field, $sets, $byId, $id, $handle)]])
                ->all();
        }

        return $data;
    }

    /**
     * @param  list<string>  $requestedFields
     * @param  list<array-key>  $stored
     */
    private function assertKnownFields(array $requestedFields, Blueprint $blueprint, array $stored = []): void
    {
        if ($requestedFields === []) {
            return;
        }

        $handles = $blueprint->fields()->all()->keys()->reject(fn ($handle) => $handle === 'slug')->values()->all();
        $unknown = array_values(array_diff($requestedFields, $handles, $stored));

        if ($unknown === []) {
            return;
        }

        sort($handles);

        throw new ToolException(sprintf(
            'unknown field%s %s — valid handles: %s',
            count($unknown) === 1 ? '' : 's',
            implode(', ', $unknown),
            implode(', ', $handles),
        ));
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $requestedFields
     * @return array<string, mixed>
     */
    private function withPreviews(array $data, Blueprint $blueprint, array $requestedFields, bool $rawFormat): array
    {
        foreach ($data as $handle => $value) {
            if (in_array($handle, $requestedFields, true)) {
                continue;
            }

            $field = $blueprint->fields()->all()->get($handle);

            if ($field?->fieldtype() instanceof Grid) {
                continue;
            }

            $raw = $value instanceof JsonSerializable ? $value->jsonSerialize() : $value;

            $encoded = json_encode($raw, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($encoded === false) {
                continue;
            }

            $richText = in_array($field?->type(), ['bard', 'markdown'], true);

            if (strlen($encoded) <= ($richText ? self::PREVIEW_THRESHOLD : self::LARGE_VALUE_THRESHOLD)) {
                continue;
            }

            $bardSets = $rawFormat && Sets::bardWithSets($field) && is_array($raw) ? $this->bardSets($raw) : [];

            $data[$handle] = match (true) {
                $field && Sets::indexed($field) => $this->setIndex($field, $this->decoded($raw)),
                $bardSets !== [] => [
                    '__preview' => $this->preview($raw, true),
                    'truncated' => true,
                    'sets' => $bardSets,
                    'note' => sprintf(
                        'NOT writable — the update tool merges into one set with {"%s": {"<id>": {...}}}, the ids under sets; fetch the whole field with %s fields: ["%s"] to change its text',
                        $handle,
                        $this->name(),
                        $handle,
                    ),
                ],
                default => [
                    '__preview' => $this->preview($raw, $richText),
                    'truncated' => true,
                    'note' => sprintf('NOT writable — fetch raw field before editing: %s with fields: ["%s"]', $this->name(), $handle),
                ],
            };
        }

        return $data;
    }

    private function preview(mixed $value, bool $richText): string
    {
        return Str::limit(match (true) {
            $richText, is_string($value) => $this->plainText($value),
            is_array($value) && array_is_list($value) => sprintf('%d items', count($value)),
            is_array($value) => sprintf('%d keys: %s', count($value), implode(', ', array_keys($value))),
            default => (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        }, self::PREVIEW_LENGTH);
    }

    /**
     * @param  array<array-key, mixed>  $nodes
     * @return list<array<string, mixed>>
     */
    private function bardSets(array $nodes): array
    {
        $sets = [];

        foreach ($nodes as $node) {
            if (! is_array($node) || ($node['type'] ?? null) !== 'set' || blank($id = data_get($node, 'attrs.id'))) {
                continue;
            }

            $set = ['id' => $id];

            if (is_string($type = data_get($node, 'attrs.values.type'))) {
                $set['type'] = $type;
            }

            if (data_get($node, 'attrs.enabled', true) === false) {
                $set['enabled'] = false;
            }

            $sets[] = $set;
        }

        return $sets;
    }

    /**
     * @param  list<mixed>  $sets
     * @return array<string, mixed>
     */
    private function setIndex(Field $field, array $sets): array
    {
        $handle = $field->handle();
        $idHandle = Sets::idHandle();

        $index = array_map(function (array $set) use ($field, $idHandle) {
            $entry = ['id' => data_get($set, $idHandle)];

            if (is_string($type = data_get($set, 'type'))) {
                $entry['type'] = $type;
            }

            if (data_get($set, 'enabled', true) === false) {
                $entry['enabled'] = false;
            }

            $entry['preview'] = $this->setPreview($field, $set);

            return $entry;
        }, array_values(array_filter($sets, is_array(...))));

        return [
            '__preview' => sprintf('%d %s', count($index), Str::plural('set', count($index))),
            'truncated' => true,
            'sets' => $index,
            'note' => sprintf(
                'NOT writable — fetch one set with %s fields: ["%s.<id>"], or the whole field with fields: ["%s"]. The update tool merges into one set with {"%s": {"<id>": {...}}}, and adds, removes, or reorders sets with the list of ids in their new order, a new set where it goes: [{"id": "<id>"}, {"type": "...", ...}]',
                $this->name(),
                $handle,
                $handle,
                $handle,
            ),
        ];
    }

    /**
     * @param  array<string, mixed>  $set
     */
    private function setPreview(Field $field, array $set): string
    {
        $texts = Sets::fieldsOf($field, $set)->all()
            ->filter(fn (Field $own) => in_array($own->type(), ['text', 'textarea', 'markdown', 'bard'], true) && filled(data_get($set, $own->handle())));

        $text = $texts->first(fn (Field $own) => in_array($own->handle(), ['title', 'heading', 'headline', 'name', 'label'], true)) ?? $texts->first();

        $value = $text
            ? data_get($set, $text->handle())
            : collect($set)->except(Sets::reservedKeys($field))->first(fn ($value) => is_string($value) && trim($value) !== '');

        return Str::limit(trim(strip_tags(is_string($value) ? $value : $this->plainText($value ?? $set))), self::SET_PREVIEW_LENGTH);
    }

    /**
     * @return list<mixed>
     */
    private function decoded(mixed $value): array
    {
        $decoded = json_decode((string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), true);

        return is_array($decoded) ? array_values($decoded) : [];
    }

    private function plainText(mixed $value): string
    {
        if (is_string($value)) {
            return strip_tags($value);
        }

        if (! is_array($value)) {
            return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        $text = '';

        array_walk_recursive($value, function ($item, $key) use (&$text) {
            if ($key === 'text' && is_string($item)) {
                $text .= $item.' ';
            }
        });

        return trim($text);
    }
}
