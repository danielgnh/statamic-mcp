<?php

use Danielgnh\StatamicMcp\Server;
use Danielgnh\StatamicMcp\Tests\Support\Fixtures;
use Danielgnh\StatamicMcp\Tools\AssetsUpdate;
use Danielgnh\StatamicMcp\Tools\EntriesCreate;
use Danielgnh\StatamicMcp\Tools\EntriesLocalize;
use Danielgnh\StatamicMcp\Tools\EntriesUpdate;
use Danielgnh\StatamicMcp\Tools\GlobalsUpdate;
use Danielgnh\StatamicMcp\Tools\NavigationsUpdate;
use Danielgnh\StatamicMcp\Tools\TermsCreate;
use Danielgnh\StatamicMcp\Tools\TermsUpdate;
use Illuminate\Support\Facades\Storage;
use Statamic\Facades\Asset;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Nav;
use Statamic\Facades\Site;
use Statamic\Facades\Stache;
use Statamic\Facades\Term;

function inventory(): void
{
    tap(Collection::make('inventory')->title('Inventory')->sites(Site::all()->map->handle()->values()->all())->routes('/inventory/{slug}'))->save();

    Blueprint::makeFromFields([
        'title' => ['type' => 'text', 'validate' => 'required', 'localizable' => true],
        'stock' => ['type' => 'integer', 'localizable' => true],
        'weight' => ['type' => 'float', 'localizable' => true],
        'blocks' => ['type' => 'replicator', 'sets' => ['main' => ['sets' => ['spec' => ['fields' => [
            ['handle' => 'count', 'field' => ['type' => 'integer']],
            ['handle' => 'parts', 'field' => ['type' => 'replicator', 'sets' => ['main' => ['sets' => ['part' => ['fields' => [
                ['handle' => 'size', 'field' => ['type' => 'float']],
            ]]]]]]],
        ]]]]]],
        'rows' => ['type' => 'grid', 'fields' => [['handle' => 'qty', 'field' => ['type' => 'integer']]]],
        'dims' => ['type' => 'group', 'fields' => [['handle' => 'width', 'field' => ['type' => 'float']]]],
        'body' => ['type' => 'bard', 'sets' => ['main' => ['sets' => ['stat' => ['fields' => [
            ['handle' => 'value', 'field' => ['type' => 'integer']],
        ]]]]]],
    ])->setHandle('item')->setNamespace('collections.inventory')->save();
}

function inventoryItem(array $data = []): Statamic\Contracts\Entries\Entry
{
    return tap(Entry::make()->collection('inventory')->slug('bolt')->data([
        'title' => 'Bolt',
        'stock' => 12,
        'weight' => 1.5,
        'blocks' => [['id' => 'spec0001', 'type' => 'spec', 'enabled' => true, 'count' => 3, 'parts' => [
            ['id' => 'part0001', 'type' => 'part', 'enabled' => true, 'size' => 0.25],
        ]]],
        'rows' => [['id' => 'row00001', 'qty' => 2]],
        'dims' => ['width' => 0.5],
        'body' => [['type' => 'set', 'attrs' => ['id' => 'stat0001', 'values' => ['type' => 'stat', 'value' => 4]]]],
        ...$data,
    ]))->save();
}

function storedItem(string $id): array
{
    Stache::clear();

    return Entry::find($id)->data()->all();
}

it('refuses a value that is not a number, because Statamic casts it to a wrong one before validating it', function (string $field, mixed $value) {
    Fixtures::site();
    inventory();

    Server::actingAs(Fixtures::makeUser('create inventory entries'))
        ->tool(EntriesCreate::class, ['collection' => 'inventory', 'data' => ['title' => 'Bolt', $field => $value]])
        ->assertHasErrors(["{$field} takes a "]);

    expect(Entry::query()->where('collection', 'inventory')->count())->toBe(0);
})->with([
    'a thousands point in an integer' => ['stock', '450.000'],
    'a thousands comma in an integer' => ['stock', '1,200'],
    'a unit in an integer' => ['stock', '€ 450'],
    'a fraction in an integer' => ['stock', 7.9],
    'a list in an integer' => ['stock', [450]],
    'an empty string in an integer' => ['stock', ''],
    'a space in an integer' => ['stock', ' '],
    'a decimal comma in a float' => ['weight', '1,5'],
    'a thousands comma in a float' => ['weight', '1,299.00'],
    'a unit in a float' => ['weight', '1.5 kg'],
    'a boolean in a float' => ['weight', true],
    'an empty string in a float' => ['weight', ''],
    'a space in a float' => ['weight', ' '],
    'a float that overflows to infinity' => ['weight', '1e999'],
]);

it('stores the numbers the Control Panel stores', function (string $field, mixed $value, mixed $stored) {
    Fixtures::site();
    inventory();

    Server::actingAs(Fixtures::makeUser('create inventory entries'))
        ->tool(EntriesCreate::class, ['collection' => 'inventory', 'data' => ['title' => 'Bolt', $field => $value]])
        ->assertOk();

    Stache::clear();

    expect(Entry::query()->where('collection', 'inventory')->first()->get($field))->toBe($stored);
})->with([
    'an integer' => ['stock', 7, 7],
    'an integer string' => ['stock', '7', 7],
    'zero' => ['stock', 0, 0],
    'a negative integer' => ['stock', -3, -3],
    'a negative integer string' => ['stock', '-3', -3],
    'a float' => ['weight', 19.99, 19.99],
    'a float string' => ['weight', '19.99', 19.99],
    'a whole number in a float' => ['weight', 20, 20.0],
    'an exponent in a float' => ['weight', '1e3', 1000.0],
]);

it('clears a number with null', function () {
    Fixtures::site();
    inventory();

    $item = inventoryItem();

    Server::actingAs(Fixtures::makeUser('edit inventory entries'))
        ->tool(EntriesUpdate::class, ['id' => $item->id(), 'data' => ['stock' => null]])
        ->assertOk();

    expect(storedItem($item->id()))->not->toHaveKey('stock');
});

it('refuses such a value nested in a set, row, group, or Bard set, naming it by id', function (array $data, string $error) {
    Fixtures::site();
    inventory();

    $item = inventoryItem();
    $before = storedItem($item->id());

    Server::actingAs(Fixtures::makeUser('edit inventory entries'))
        ->tool(EntriesUpdate::class, ['id' => $item->id(), 'data' => $data])
        ->assertHasErrors([$error]);

    expect(storedItem($item->id()))->toBe($before);
})->with([
    'a set patched by id' => [['blocks' => ['spec0001' => ['count' => '1,200']]], 'blocks.spec0001.count takes a whole number'],
    'a set in a list' => [['blocks' => [['id' => 'spec0001', 'type' => 'spec', 'count' => '1,200']]], 'blocks.spec0001.count takes a whole number'],
    'a new set' => [['blocks' => [['id' => 'spec0001'], ['type' => 'spec', 'count' => '1,200']]], 'blocks.1.count takes a whole number'],
    'a set inside a set, both patched by id' => [['blocks' => ['spec0001' => ['parts' => ['part0001' => ['size' => '1,5']]]]], 'blocks.spec0001.parts.part0001.size takes a number'],
    'a grid row patched by id' => [['rows' => ['row00001' => ['qty' => '1,200']]], 'rows.row00001.qty takes a whole number'],
    'a grid row in a list' => [['rows' => [['id' => 'row00001', 'qty' => '1,200']]], 'rows.row00001.qty takes a whole number'],
    'a group' => [['dims' => ['width' => '1,5']], 'dims.width takes a number'],
    'a Bard set patched by id' => [['body' => ['stat0001' => ['value' => '1,200']]], 'body.stat0001.value takes a whole number'],
    'a Bard set in a whole document' => [['body' => [['type' => 'set', 'attrs' => ['id' => 'stat0001', 'values' => ['type' => 'stat', 'value' => '1,200']]]]], 'body.stat0001.value takes a whole number'],
]);

it('does not refuse a stored non-number sent back unchanged, though it is cast as in the Control Panel form', function () {
    Fixtures::site();
    inventory();

    $item = inventoryItem([
        'stock' => 'about ten',
        'blocks' => [['id' => 'spec0001', 'type' => 'spec', 'enabled' => true, 'count' => 'many']],
    ]);

    Server::actingAs(Fixtures::makeUser('edit inventory entries'))
        ->tool(EntriesUpdate::class, ['id' => $item->id(), 'data' => [
            'title' => 'Hex bolt',
            'stock' => 'about ten',
            'blocks' => [['id' => 'spec0001', 'type' => 'spec', 'enabled' => true, 'count' => 'many']],
        ]])
        ->assertOk();

    expect(storedItem($item->id()))
        ->title->toBe('Hex bolt')
        ->stock->toBe(0);
});

it('refuses a value that is not a number in a localization', function () {
    Fixtures::multisite();
    inventory();

    $origin = inventoryItem();

    Server::actingAs(Fixtures::makeUser('edit inventory entries', 'access en site', 'access de site'))
        ->tool(EntriesLocalize::class, ['id' => $origin->id(), 'site' => 'de', 'data' => ['stock' => 'sieben']])
        ->assertHasErrors(['stock takes a whole number']);

    Stache::clear();

    expect(Entry::query()->where('collection', 'inventory')->count())->toBe(1);
});

it('refuses a value that is not a number in a new term and in a term update', function () {
    Fixtures::site();
    Fixtures::tags();

    Blueprint::find('taxonomies.tags.tag')->ensureField('rank', ['type' => 'integer'])->save();

    Server::actingAs(Fixtures::makeUser('create tags terms', 'edit tags terms'))
        ->tool(TermsCreate::class, ['taxonomy' => 'tags', 'data' => ['title' => 'Bolts', 'rank' => 'first']])
        ->assertHasErrors(['rank takes a whole number']);

    expect(Term::query()->where('taxonomy', 'tags')->count())->toBe(0);

    tap(Term::make('bolts')->taxonomy('tags')->data(['title' => 'Bolts', 'rank' => 1]))->save();

    Server::actingAs(Fixtures::makeUser('edit tags terms'))
        ->tool(TermsUpdate::class, ['id' => 'tags::bolts', 'data' => ['rank' => 'second']])
        ->assertHasErrors(['rank takes a whole number']);

    Stache::clear();

    expect(Term::find('tags::bolts')->get('rank'))->toBe(1);
});

it('refuses a value that is not a number in a global set', function () {
    Fixtures::site();
    Fixtures::settings();

    Blueprint::find('globals.settings')->ensureField('items_per_page', ['type' => 'integer'])->save();

    Server::actingAs(Fixtures::makeUser('edit settings globals'))
        ->tool(GlobalsUpdate::class, ['handle' => 'settings', 'data' => ['items_per_page' => 'twelve']])
        ->assertHasErrors(['items_per_page takes a whole number']);

    Stache::clear();

    expect(GlobalSet::findByHandle('settings')->in('en')->data()->all())->toBe(['site_name' => 'Acme']);
});

it("refuses a value that is not a number in an asset's metadata", function () {
    Fixtures::site();
    Fixtures::assetContainer('images');
    Storage::disk('images')->put('hero.png', Fixtures::tinyPng());

    Blueprint::find('assets.images')->ensureField('priority', ['type' => 'integer'])->save();

    Server::actingAs(Fixtures::makeUser('edit images assets'))
        ->tool(AssetsUpdate::class, ['container' => 'images', 'path' => 'hero.png', 'data' => ['priority' => 'high']])
        ->assertHasErrors(['priority takes a whole number']);

    expect(Asset::find('images::hero.png')->data()->get('priority'))->toBeNull();
});

it("refuses a value that is not a number in a navigation branch's data", function () {
    Fixtures::site();
    Fixtures::pages();
    Fixtures::nav();

    Blueprint::find('navigation.main')->ensureField('weight', ['type' => 'integer'])->save();

    Server::actingAs(Fixtures::makeUser('edit main nav'))
        ->tool(NavigationsUpdate::class, ['handle' => 'main', 'tree' => [
            ['id' => 'b-docs', 'title' => 'Docs', 'url' => 'https://docs.example.com', 'data' => ['weight' => 'heavy']],
        ]])
        ->assertHasErrors(['tree.0.data.weight takes a whole number']);

    expect(Nav::find('main')->in('en')->tree())->toBe([]);
});
