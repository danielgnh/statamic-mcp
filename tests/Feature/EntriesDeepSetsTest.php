<?php

use Danielgnh\StatamicMcp\Server;
use Danielgnh\StatamicMcp\Tests\Support\Fixtures;
use Danielgnh\StatamicMcp\Tools\EntriesGet;
use Danielgnh\StatamicMcp\Tools\EntriesUpdate;
use Illuminate\Support\Facades\Auth;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Testing\TestResponse;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;

/**
 * A page builder whose columns set nests its own sections, and whose text
 * sets hold a Bard body with sets of its own: the shape of a site whose
 * blocks combine other blocks.
 */
function makeDeepCollection(): void
{
    tap(
        Collection::make('deep')
            ->title('Deep')
            ->sites(Site::all()->map->handle()->values()->all())
            ->routes('/deep/{slug}')
    )->save();

    $text = ['fields' => [
        ['handle' => 'heading', 'field' => ['type' => 'text']],
        ['handle' => 'body', 'field' => ['type' => 'bard', 'sets' => [
            'main' => ['sets' => [
                'image' => ['fields' => [
                    ['handle' => 'alt', 'field' => ['type' => 'text', 'validate' => 'required']],
                ]],
                'buttons' => ['fields' => [
                    ['handle' => 'links', 'field' => ['type' => 'grid', 'fields' => [
                        ['handle' => 'label', 'field' => ['type' => 'text']],
                    ]]],
                ]],
            ]],
        ]]],
    ]];

    Blueprint::makeFromFields([
        'title' => ['type' => 'text', 'validate' => 'required'],
        'intro' => ['type' => 'bard', 'sets' => [
            'main' => ['sets' => [
                'callout' => ['fields' => [
                    ['handle' => 'text', 'field' => ['type' => 'text']],
                ]],
            ]],
        ]],
        'blocks' => ['type' => 'replicator', 'sets' => [
            'main' => ['sets' => [
                'text' => $text,
                'columns' => ['fields' => [
                    ['handle' => 'heading', 'field' => ['type' => 'text']],
                    ['handle' => 'sections', 'field' => ['type' => 'replicator', 'sets' => [
                        'main' => ['sets' => ['text' => $text]],
                    ]]],
                ]],
            ]],
        ]],
    ])->setHandle('deep')->setNamespace('collections.deep')->save();
}

function bardSet(string $id, string $type, array $values, ?bool $enabled = null): array
{
    return ['type' => 'set', 'attrs' => array_filter([
        'id' => $id,
        'enabled' => $enabled,
        'values' => ['type' => $type, ...$values],
    ], fn ($value) => $value !== null)];
}

function paragraph(string $text): array
{
    return ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]];
}

function deepBlocks(): array
{
    return [
        ['id' => 'text0001', 'type' => 'text', 'enabled' => true, 'heading' => 'About', 'body' => [
            paragraph('Who we are.'),
            bardSet('img00001', 'image', ['alt' => 'Our office']),
            paragraph('What we do.'),
            bardSet('btn00001', 'buttons', ['links' => [['id' => 'lnk00001', 'label' => 'Call us']]]),
        ]],
        ['id' => 'cols0001', 'type' => 'columns', 'enabled' => true, 'heading' => 'Services', 'sections' => [
            ['id' => 'text0002', 'type' => 'text', 'enabled' => true, 'heading' => 'Buy', 'body' => [
                paragraph('Find a home.'),
                bardSet('img00002', 'image', ['alt' => 'A house']),
            ]],
            ['id' => 'text0003', 'type' => 'text', 'enabled' => true, 'heading' => 'Sell', 'body' => [paragraph('Sell yours.')]],
        ]],
    ];
}

function makeDeepPage(array $overrides = []): Statamic\Contracts\Entries\Entry
{
    makeDeepCollection();

    return tap(Entry::make()->collection('deep')->slug('home')->data([
        'title' => 'Home',
        'intro' => [paragraph('Hello.'), bardSet('call0001', 'callout', ['text' => 'Open today'])],
        'blocks' => deepBlocks(),
        ...$overrides,
    ]))->save();
}

function updateDeep(Statamic\Contracts\Entries\Entry $entry, array $data): TestResponse
{
    return Server::actingAs(Fixtures::makeUser('edit deep entries'))
        ->tool(EntriesUpdate::class, ['id' => $entry->id(), 'data' => $data]);
}

/**
 * @return array<string, mixed>
 */
function deepGetPayload(array $arguments): array
{
    test()->actingAs(Fixtures::makeUser('view deep entries'));

    $response = (new EntriesGet)->handle(new Request($arguments));

    Auth::forgetGuards();

    expect($response->isError())->toBeFalse();

    return json_decode((string) $response->content(), true);
}

function storedDeep(Statamic\Contracts\Entries\Entry $entry, string $key): mixed
{
    return data_get(Entry::find($entry->id())->data()->all(), $key);
}

it('merges into a bard set by its id, leaving the text and the other sets as stored', function () {
    Fixtures::site();
    $entry = makeDeepPage();

    updateDeep($entry, ['intro' => ['call0001' => ['text' => 'Closed today']]])->assertOk();

    expect(storedDeep($entry, 'intro'))->toBe([paragraph('Hello.'), bardSet('call0001', 'callout', ['text' => 'Closed today'])]);
});

it('merges into a bard set inside a set, and into a grid inside that bard set', function () {
    Fixtures::site();
    $entry = makeDeepPage();

    updateDeep($entry, ['blocks' => ['text0001' => ['body' => ['img00001' => ['alt' => 'The team']]]]])->assertOk();
    updateDeep($entry, ['blocks' => ['text0001' => ['body' => ['btn00001' => ['links' => ['lnk00001' => ['label' => 'Write us']]]]]]])->assertOk();

    $body = storedDeep($entry, 'blocks.0.body');

    expect($body[0])->toBe(paragraph('Who we are.'))
        ->and($body[1])->toBe(bardSet('img00001', 'image', ['alt' => 'The team']))
        ->and($body[2])->toBe(paragraph('What we do.'))
        ->and($body[3])->toBe(bardSet('btn00001', 'buttons', ['links' => [['id' => 'lnk00001', 'label' => 'Write us']]]))
        ->and(storedDeep($entry, 'blocks.0.heading'))->toBe('About');
});

it('removes a bard set with null and hides one with enabled', function () {
    Fixtures::site();
    $entry = makeDeepPage();

    updateDeep($entry, ['blocks' => ['text0001' => ['body' => ['img00001' => null, 'btn00001' => ['enabled' => false]]]]])->assertOk();

    expect(storedDeep($entry, 'blocks.0.body'))->toBe([
        paragraph('Who we are.'),
        paragraph('What we do.'),
        bardSet('btn00001', 'buttons', ['links' => [['id' => 'lnk00001', 'label' => 'Call us']]], enabled: false),
    ]);

    updateDeep($entry, ['blocks' => ['text0001' => ['body' => ['btn00001' => ['enabled' => true]]]]])->assertOk();

    expect(storedDeep($entry, 'blocks.0.body.2'))->toBe(bardSet('btn00001', 'buttons', ['links' => [['id' => 'lnk00001', 'label' => 'Call us']]]));
});

it('refuses a bard set patch that changes its id or type, names an unknown field, or breaks a rule', function () {
    Fixtures::site();
    $entry = makeDeepPage();

    updateDeep($entry, ['intro' => ['call0001' => ['type' => 'image']]])
        ->assertHasErrors(['intro.call0001 is a callout set — to change its type, send the whole intro']);

    updateDeep($entry, ['intro' => ['call0001' => ['id' => 'other001']]])
        ->assertHasErrors(["intro.call0001 carries id \"other001\" — a set's id is its key and never changes"]);

    updateDeep($entry, ['intro' => ['call0001' => ['txt' => 'x']]])
        ->assertHasErrors(['unknown field txt in intro.call0001']);

    updateDeep($entry, ['blocks' => ['text0001' => ['body' => ['img00001' => ['alt' => null]]]]])
        ->assertHasErrors(['blocks.text0001.body.img00001.alt']);

    updateDeep($entry, ['intro' => ['nope0001' => ['text' => 'x']]])
        ->assertHasErrors(["no set with id 'nope0001' in intro — existing sets: call0001 (callout)"]);

    expect(storedDeep($entry, 'intro.1'))->toBe(bardSet('call0001', 'callout', ['text' => 'Open today']))
        ->and(storedDeep($entry, 'blocks.0.body.1'))->toBe(bardSet('img00001', 'image', ['alt' => 'Our office']));
});

it('keeps find and replace on a bard field, and a whole bard value still replaces it', function () {
    Fixtures::site();
    $entry = makeDeepPage();

    updateDeep($entry, ['intro' => ['find' => 'Hello.', 'replace' => 'Hi.']])->assertOk();

    expect(storedDeep($entry, 'intro.0'))->toBe(paragraph('Hi.'));

    updateDeep($entry, ['intro' => [paragraph('Fresh.')]])->assertOk();

    expect(storedDeep($entry, 'intro'))->toBe([paragraph('Fresh.')]);
});

it('saves nothing when a bard set patch changes nothing', function () {
    Fixtures::site();
    $entry = makeDeepPage();

    updateDeep($entry, ['intro' => ['call0001' => ['text' => 'Open today']]])
        ->assertOk()
        ->assertSee('no-op');
});

it('finds a set nested in another set by its id alone', function () {
    Fixtures::site();
    $entry = makeDeepPage();

    updateDeep($entry, ['blocks' => ['text0003' => ['heading' => 'Sell fast']]])->assertOk();

    expect(storedDeep($entry, 'blocks.1.sections.1.heading'))->toBe('Sell fast')
        ->and(storedDeep($entry, 'blocks.1.sections.0.heading'))->toBe('Buy')
        ->and(storedDeep($entry, 'blocks.1.heading'))->toBe('Services');
});

it('finds a bard set nested in another set by its id alone, and removes one with null', function () {
    Fixtures::site();
    $entry = makeDeepPage();

    updateDeep($entry, ['blocks' => ['img00002' => ['alt' => 'A garden']]])->assertOk();

    expect(storedDeep($entry, 'blocks.1.sections.0.body.1'))->toBe(bardSet('img00002', 'image', ['alt' => 'A garden']));

    updateDeep($entry, ['blocks' => ['img00002' => null]])->assertOk();

    expect(storedDeep($entry, 'blocks.1.sections.0.body'))->toBe([paragraph('Find a home.')]);
});

it('names the path of a nested set in its errors', function () {
    Fixtures::site();
    $entry = makeDeepPage();

    updateDeep($entry, ['blocks' => ['img00002' => ['alt' => null]]])
        ->assertHasErrors(['blocks.cols0001.sections.text0002.body.img00002.alt']);

    updateDeep($entry, ['blocks' => ['img00002' => ['type' => 'buttons']]])
        ->assertHasErrors(['blocks.cols0001.sections.text0002.body.img00002 is a image set']);
});

it('prefers a set of the addressed field over a nested one with the same id', function () {
    Fixtures::site();
    $blocks = deepBlocks();
    $blocks[1]['sections'][1]['id'] = 'text0001';
    $entry = makeDeepPage(['blocks' => $blocks]);

    updateDeep($entry, ['blocks' => ['text0001' => ['heading' => 'Top']]])->assertOk();

    expect(storedDeep($entry, 'blocks.0.heading'))->toBe('Top')
        ->and(storedDeep($entry, 'blocks.1.sections.1.heading'))->toBe('Sell');
});

it('refuses an id that several nested sets share, listing where they are', function () {
    Fixtures::site();
    $blocks = deepBlocks();
    $blocks[1]['sections'][1]['body'][] = bardSet('img00001', 'image', ['alt' => 'Twin']);
    $entry = makeDeepPage(['blocks' => $blocks]);

    updateDeep($entry, ['blocks' => ['img00001' => ['alt' => 'x']]])
        ->assertHasErrors(["id 'img00001' is shared by 2 sets nested in blocks: blocks.text0001.body.img00001, blocks.cols0001.sections.text0003.body.img00001 — address one by its path"]);
});

it('counts a nested set under a set without an id, so a shared id is never taken as unique', function () {
    Fixtures::site();
    $blocks = deepBlocks();
    $twin = $blocks[0];
    unset($twin['id']);
    $blocks[] = $twin;
    $entry = makeDeepPage(['blocks' => $blocks]);

    updateDeep($entry, ['blocks' => ['img00001' => ['alt' => 'Which']]])
        ->assertHasErrors(["id 'img00001' is shared by 2 sets nested in blocks: blocks.text0001.body.img00001, blocks.(a set without an id).body.img00001 — their paths do not tell them apart, so send the whole blocks"]);

    expect(storedDeep($entry, 'blocks.0.body.1.attrs.values.alt'))->toBe('Our office');
});

it('does not offer the same path twice when the sets holding a shared id share their id too', function () {
    Fixtures::site();
    $blocks = deepBlocks();
    $blocks[] = $blocks[1];
    $entry = makeDeepPage(['blocks' => $blocks]);

    updateDeep($entry, ['blocks' => ['img00002' => ['alt' => 'x']]])
        ->assertHasErrors(["id 'img00002' is shared by 2 sets nested in blocks: blocks.cols0001.sections.text0002.body.img00002, blocks.cols0001.sections.text0002.body.img00002 — their paths do not tell them apart, so send the whole blocks"]);
});

it('says what a bard set takes when it is sent something other than an object', function () {
    Fixtures::site();
    $entry = makeDeepPage();

    updateDeep($entry, ['intro' => ['call0001' => 'oops']])
        ->assertHasErrors(['intro.call0001 must be an object of field values to merge into that set, or null to remove it']);
});

it('still lists the sets of the field when an id is found nowhere', function () {
    Fixtures::site();
    $entry = makeDeepPage();

    updateDeep($entry, ['blocks' => ['nope0001' => ['heading' => 'x']]])
        ->assertHasErrors(["no set with id 'nope0001' in blocks — existing sets: text0001 (text), cols0001 (columns)"]);
});

it('lists the sets of a long bard field in its preview, so they can be addressed without fetching the text', function () {
    Fixtures::site();
    $long = str_repeat('Words and more words. ', 40);
    $entry = makeDeepPage(['intro' => [
        paragraph($long),
        bardSet('call0001', 'callout', ['text' => 'Open today']),
        bardSet('call0002', 'callout', ['text' => 'Closed Sundays'], enabled: false),
    ]]);

    $payload = deepGetPayload(['id' => $entry->id()]);

    expect($payload['data']['intro']['truncated'])->toBeTrue()
        ->and($payload['data']['intro']['sets'])->toBe([
            ['id' => 'call0001', 'type' => 'callout'],
            ['id' => 'call0002', 'type' => 'callout', 'enabled' => false],
        ]);
});

it('counts a nested set inside a group, which no path passes through, so a shared id is never taken as unique', function () {
    Fixtures::site();
    tap(Collection::make('boxed')->title('Boxed')->sites(Site::all()->map->handle()->values()->all())->routes('/boxed/{slug}'))->save();
    $item = ['fields' => [['handle' => 'label', 'field' => ['type' => 'text']]]];
    $inner = ['type' => 'replicator', 'sets' => ['main' => ['sets' => ['item' => $item]]]];
    Blueprint::makeFromFields([
        'title' => ['type' => 'text'],
        'blocks' => ['type' => 'replicator', 'sets' => ['main' => ['sets' => [
            'wrap' => ['fields' => [
                ['handle' => 'inner', 'field' => $inner],
                ['handle' => 'box', 'field' => ['type' => 'group', 'fields' => [['handle' => 'inner', 'field' => $inner]]]],
            ]],
        ]]]],
    ])->setHandle('boxed')->setNamespace('collections.boxed')->save();
    $item = fn (string $label) => ['id' => 'item0001', 'type' => 'item', 'enabled' => true, 'label' => $label];
    $entry = tap(Entry::make()->collection('boxed')->slug('p')->data(['title' => 'P', 'blocks' => [
        ['id' => 'wrap0001', 'type' => 'wrap', 'enabled' => true, 'inner' => [$item('Loose')], 'box' => ['inner' => [$item('Boxed')]]],
    ]]))->save();

    Server::actingAs(Fixtures::makeUser('edit boxed entries'))
        ->tool(EntriesUpdate::class, ['id' => $entry->id(), 'data' => ['blocks' => ['item0001' => ['label' => 'Which']]]])
        ->assertHasErrors(["id 'item0001' is shared by 2 sets nested in blocks: blocks.wrap0001.inner.item0001, blocks.wrap0001.box.inner.item0001 — their paths do not tell them apart, so send the whole blocks"]);

    expect(data_get(Entry::find($entry->id())->get('blocks'), '0.inner.0.label'))->toBe('Loose');
});

it('keeps the shape error for an object of text sent to a bard field with sets', function () {
    Fixtures::site();
    $entry = makeDeepPage();

    updateDeep($entry, ['intro' => ['text' => 'Hello']])
        ->assertHasErrors(['intro must be a list of ProseMirror nodes, an HTML string, or an object keyed by set id']);
});

it('counts a nested set in data the blueprint no longer describes, so a shared id is never taken as unique', function () {
    Fixtures::site();
    $blocks = deepBlocks();
    $blocks[0]['old_body'] = [bardSet('img00002', 'image', ['alt' => 'Old'])];
    $blocks[] = ['id' => 'old00001', 'type' => 'legacy', 'enabled' => true, 'items' => [
        ['id' => 'text0003', 'type' => 'text', 'heading' => 'Old'],
    ]];
    $entry = makeDeepPage(['blocks' => $blocks]);

    updateDeep($entry, ['blocks' => ['img00002' => ['alt' => 'x']]])
        ->assertHasErrors(["id 'img00002' is shared by 2 sets nested in blocks: blocks.text0001.old_body.img00002, blocks.cols0001.sections.text0002.body.img00002 — their paths do not tell them apart, so send the whole blocks"]);

    updateDeep($entry, ['blocks' => ['text0003' => ['heading' => 'x']]])
        ->assertHasErrors(["id 'text0003' is shared by 2 sets nested in blocks: blocks.cols0001.sections.text0003, blocks.old00001.items.text0003 — their paths do not tell them apart, so send the whole blocks"]);

    expect(storedDeep($entry, 'blocks.1.sections.1.heading'))->toBe('Sell');
});

it('keeps the shape error for a document part sent to a bard field with sets', function () {
    Fixtures::site();
    $entry = makeDeepPage();

    updateDeep($entry, ['intro' => ['content' => [paragraph('Hello')]]])
        ->assertHasErrors(['intro must be a list of ProseMirror nodes, an HTML string, or an object keyed by set id']);
});

it('counts a nested set left in a field whose type has changed', function () {
    Fixtures::site();
    $blocks = deepBlocks();
    $blocks[0]['heading'] = [bardSet('img00002', 'image', ['alt' => 'Old'])];
    $entry = makeDeepPage(['blocks' => $blocks]);

    updateDeep($entry, ['blocks' => ['img00002' => ['alt' => 'x']]])
        ->assertHasErrors(["id 'img00002' is shared by 2 sets nested in blocks: blocks.text0001.heading.img00002, blocks.cols0001.sections.text0002.body.img00002 — their paths do not tell them apart, so send the whole blocks"]);
});

it('does not take an object that merely has an id, in data no field describes, for a set', function () {
    Fixtures::site();
    $blocks = deepBlocks();
    $blocks[0]['old_body'] = [['type' => 'paragraph', 'attrs' => ['id' => 'img00002'], 'content' => []]];
    $blocks[0]['old_meta'] = ['ref' => ['id' => 'img00002', 'label' => 'Jump']];
    $entry = makeDeepPage(['blocks' => $blocks]);

    updateDeep($entry, ['blocks' => ['img00002' => ['alt' => 'x']]])->assertOk();

    expect(storedDeep($entry, 'blocks.1.sections.0.body.1.attrs.values.alt'))->toBe('x');
});
