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

it('names a bard set nested in another set by its path of ids in its errors', function () {
    Fixtures::site();
    $entry = makeDeepPage();
    $patch = fn (array $set) => ['blocks' => ['cols0001' => ['sections' => ['text0002' => ['body' => ['img00002' => $set]]]]]];

    updateDeep($entry, $patch(['alt' => null]))
        ->assertHasErrors(['blocks.cols0001.sections.text0002.body.img00002.alt']);

    updateDeep($entry, $patch(['type' => 'buttons']))
        ->assertHasErrors(['blocks.cols0001.sections.text0002.body.img00002 is a image set']);
});

it('says what a bard set takes when it is sent something other than an object', function () {
    Fixtures::site();
    $entry = makeDeepPage();

    updateDeep($entry, ['intro' => ['call0001' => 'oops']])
        ->assertHasErrors(['intro.call0001 must be an object of field values to merge into that set, or null to remove it']);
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

it('keeps the shape error for an object of text sent to a bard field with sets', function () {
    Fixtures::site();
    $entry = makeDeepPage();

    updateDeep($entry, ['intro' => ['text' => 'Hello']])
        ->assertHasErrors(['intro must be a list of ProseMirror nodes, an HTML string, or an object keyed by set id']);
});

it('keeps the shape error for a document part or a whole document object sent to a bard field with sets', function () {
    Fixtures::site();
    $entry = makeDeepPage();

    updateDeep($entry, ['intro' => ['content' => [paragraph('Hello')]]])
        ->assertHasErrors(['intro must be a list of ProseMirror nodes, an HTML string, or an object keyed by set id']);

    updateDeep($entry, ['intro' => ['type' => 'doc', 'content' => [paragraph('Whole.')]]])
        ->assertHasErrors(['intro must be a list of ProseMirror nodes, an HTML string, or an object keyed by set id']);

    expect(storedDeep($entry, 'intro.0'))->toBe(paragraph('Hello.'));
});

it('refuses an empty object sent to a bard field with sets instead of clearing its text', function () {
    Fixtures::site();
    $entry = makeDeepPage();

    updateDeep($entry, ['intro' => []])
        ->assertHasErrors(['intro is empty — send null to clear the field, the whole document to replace it, or an object keyed by set id to merge']);

    updateDeep($entry, ['blocks' => ['text0001' => ['body' => []]]])
        ->assertHasErrors(['blocks.text0001.body is empty']);

    expect(storedDeep($entry, 'intro'))->toBe([paragraph('Hello.'), bardSet('call0001', 'callout', ['text' => 'Open today'])])
        ->and(storedDeep($entry, 'blocks.0.body.1'))->toBe(bardSet('img00001', 'image', ['alt' => 'Our office']));
});

it('points a bard preview sent back at the whole field, never at a set selector', function () {
    Fixtures::site();
    $entry = makeDeepPage(['intro' => [paragraph(str_repeat('Words and more words. ', 40)), bardSet('call0001', 'callout', ['text' => 'Open today'])]]);

    $preview = deepGetPayload(['id' => $entry->id()])['data']['intro'];

    updateDeep($entry, ['intro' => $preview])
        ->assertHasErrors(['field intro is a truncated preview object from entries_get, not raw content — fetch the raw value first (entries_get with fields: ["intro"]) and send that back'])
        ->assertDontSee('intro.<id>');
});

it('lists the sets of a long bard field only in the raw format, whose ids an update takes', function () {
    Fixtures::site();
    $entry = makeDeepPage(['intro' => [paragraph(str_repeat('Words and more words. ', 40)), bardSet('call0001', 'callout', ['text' => 'Open today'])]]);

    $intro = deepGetPayload(['id' => $entry->id(), 'format' => 'augmented'])['data']['intro'];

    expect($intro['truncated'] ?? null)->toBeTrue()
        ->and($intro)->not->toHaveKey('sets');
});

it('refuses a bard set patch on a field stored as html, whose sets have no ids', function () {
    Fixtures::site();
    $entry = makeDeepPage(['intro' => '<p>Hello.</p>']);

    updateDeep($entry, ['intro' => ['call0001' => ['text' => 'x']]])
        ->assertHasErrors(['intro is stored as HTML, so its sets have no ids — send the whole intro']);

    expect(storedDeep($entry, 'intro'))->toBe('<p>Hello.</p>');
});

it('names a bard set by its id when it refuses a key in it, by id or in a whole document', function () {
    Fixtures::site();
    $entry = makeDeepPage();

    updateDeep($entry, ['intro' => [paragraph('Hello.'), bardSet('call0001', 'callout', ['txt' => 'x'])]])
        ->assertHasErrors(['unknown field txt in intro.call0001 — valid handles: text']);

    updateDeep($entry, ['blocks' => ['text0001' => ['body' => ['img00001' => ['altt' => 'x']]]]])
        ->assertHasErrors(['unknown field altt in blocks.text0001.body.img00001 — valid handles: alt']);

    updateDeep($entry, ['intro' => [paragraph('Hello.'), ['type' => 'set', 'attrs' => ['values' => ['type' => 'callout', 'txt' => 'x']]]]])
        ->assertHasErrors(['unknown field txt in intro.1.attrs.values']);
});

it('tells how to merge into a set of a long bard field in its preview note', function () {
    Fixtures::site();
    $entry = makeDeepPage(['intro' => [paragraph(str_repeat('Words and more words. ', 40)), bardSet('call0001', 'callout', ['text' => 'Open today'])]]);

    expect(deepGetPayload(['id' => $entry->id()])['data']['intro']['note'])
        ->toBe('NOT writable — the update tool merges into one set with {"intro": {"<id>": {...}}}, the ids under sets; fetch the whole field with entries_get fields: ["intro"] to change its text');
});

it('gives the shape error for a document or a node sent as an object, whatever its key order or the stored text', function () {
    Fixtures::site();
    $shapeError = 'intro must be a list of ProseMirror nodes, an HTML string, or an object keyed by set id';

    updateDeep(makeDeepPage(), ['intro' => ['attrs' => ['id' => 'call0001', 'values' => ['type' => 'callout']], 'type' => 'set']])
        ->assertHasErrors([$shapeError]);

    updateDeep(makeDeepPage(['intro' => '<p>Hello.</p>']), ['intro' => ['type' => 'doc', 'content' => [paragraph('Whole.')]]])
        ->assertHasErrors([$shapeError]);
});

it('keeps the plain preview for a long bard field that stores no set with an id', function () {
    Fixtures::site();
    $entry = makeDeepPage(['intro' => [paragraph(str_repeat('Words and more words. ', 40))]]);

    $intro = deepGetPayload(['id' => $entry->id()])['data']['intro'];

    expect($intro)->not->toHaveKey('sets')
        ->and($intro['note'])->toBe('NOT writable — fetch raw field before editing: entries_get with fields: ["intro"]');
});
