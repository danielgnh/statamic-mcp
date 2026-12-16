<?php

use Danielgnh\StatamicMcp\Server;
use Danielgnh\StatamicMcp\Tests\Support\Fixtures;
use Danielgnh\StatamicMcp\Tools\GlobalsUpdate;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Statamic\Contracts\Globals\GlobalRepository;
use Statamic\Events\GlobalVariablesSaving;
use Statamic\Facades\Blink;
use Statamic\Facades\Blueprint;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Stache;

it('shallow-merges data into the default site localization', function () {
    Fixtures::site();
    Fixtures::settings();

    $user = Fixtures::makeUser('edit settings globals');

    Server::actingAs($user)
        ->tool(GlobalsUpdate::class, [
            'handle' => 'settings',
            'data' => ['footer_text' => 'Hi'],
        ])
        ->assertOk()
        ->assertSee('updated — live')
        ->assertDontSee('"data"');

    // Rehydrate from disk: the Stache array cache aliases in-request
    // instances — only a cleared cache proves the write persisted.
    Stache::clear();

    expect(GlobalSet::findByHandle('settings')->in('en')->data()->all())
        ->toEqual(['site_name' => 'Acme', 'footer_text' => 'Hi']);
});

it('creates a missing site localization transparently on first write', function () {
    Fixtures::multisite();
    Fixtures::settings();

    GlobalSet::findByHandle('settings')->sites(['en', 'de'])->save();

    $user = Fixtures::makeUser('edit settings globals', 'access de site');

    Server::actingAs($user)
        ->tool(GlobalsUpdate::class, [
            'handle' => 'settings',
            'data' => ['site_name' => 'Acme DE'],
            'site' => 'de',
        ])
        ->assertOk()
        ->assertSee('"site":"de"');

    Stache::clear();

    expect(GlobalSet::findByHandle('settings')->in('de')->data()->all())
        ->toEqual(['site_name' => 'Acme DE']);
});

it('stores an explicit null to clear a variable', function () {
    Fixtures::site();
    Fixtures::settings();

    GlobalSet::findByHandle('settings')->in('en')
        ->data(['site_name' => 'Acme', 'footer_text' => 'Old'])->save();

    Server::actingAs(Fixtures::makeUser('edit settings globals'))
        ->tool(GlobalsUpdate::class, [
            'handle' => 'settings',
            'data' => ['footer_text' => null],
        ])
        ->assertOk();

    Stache::clear();

    expect(GlobalSet::findByHandle('settings')->in('en')->data()->get('footer_text'))
        ->toBeNull();
});

it('rejects unknown variable keys with a did-you-mean hint', function () {
    Fixtures::site();
    Fixtures::settings();

    $user = Fixtures::makeUser('edit settings globals');

    Server::actingAs($user)
        ->tool(GlobalsUpdate::class, [
            'handle' => 'settings',
            'data' => ['site_nam' => 'X'],
        ])
        ->assertHasErrors()
        ->assertSee("did you mean 'site_name' instead of 'site_nam'?");
});

it('accepts free-form keys on a set without a blueprint', function () {
    Fixtures::site();

    // No 'globals.footer' blueprint: Statamic's fallback blueprint is
    // generated from CURRENT values, so it must never reject new keys.
    $footer = GlobalSet::make('footer')->title('Footer');
    $footer->save();
    $footer->in('en')->data(['tagline' => 'Bye'])->save();

    Server::actingAs(Fixtures::makeUser('edit footer globals'))
        ->tool(GlobalsUpdate::class, [
            'handle' => 'footer',
            'data' => ['copyright' => '2026 Acme'],
        ])
        ->assertOk();

    Stache::clear();

    expect(GlobalSet::findByHandle('footer')->in('en')->data()->all())
        ->toEqual(['tagline' => 'Bye', 'copyright' => '2026 Acme']);
});

it('rejects reserved keys even on a set without a blueprint', function () {
    Fixtures::site();

    $footer = GlobalSet::make('footer')->title('Footer');
    $footer->save();

    // The global-variables Stache store silently strips an 'origin' data key
    // on rehydration (vendor GlobalVariablesStore) — a reserved-key write
    // would be silent data loss on the next read.
    Server::actingAs(Fixtures::makeUser('edit footer globals'))
        ->tool(GlobalsUpdate::class, [
            'handle' => 'footer',
            'data' => ['origin' => 'en'],
        ])
        ->assertHasErrors(['field origin is reserved — never writable via data']);
});

it('is a no-op when the merged result equals current data', function () {
    Fixtures::site();
    Fixtures::settings();

    $user = Fixtures::makeUser('edit settings globals');

    Server::actingAs($user)
        ->tool(GlobalsUpdate::class, [
            'handle' => 'settings',
            'data' => ['site_name' => 'Acme'],
        ])
        ->assertOk()
        ->assertSee('no-op — merged data equals current data; nothing saved');
});

it('does not mistake a null-clear of an empty-string value for a no-op', function () {
    Fixtures::site();
    Fixtures::settings();

    GlobalSet::findByHandle('settings')->in('en')
        ->data(['site_name' => 'Acme', 'footer_text' => ''])->save();

    // Loose comparison would juggle null == '' into a false no-op,
    // silently dropping the write (the ComparesPatchData strict rule).
    Server::actingAs(Fixtures::makeUser('edit settings globals'))
        ->tool(GlobalsUpdate::class, [
            'handle' => 'settings',
            'data' => ['footer_text' => null],
        ])
        ->assertOk()
        ->assertSee('updated — live');

    Stache::clear();

    expect(GlobalSet::findByHandle('settings')->in('en')->data()->get('footer_text'))
        ->toBeNull();
});

it('rejects preview objects round-tripped from globals_get', function () {
    Fixtures::site();
    Fixtures::settings();

    Server::actingAs(Fixtures::makeUser('edit settings globals'))
        ->tool(GlobalsUpdate::class, [
            'handle' => 'settings',
            'data' => ['footer_text' => ['__preview' => 'A long…', 'truncated' => true, 'note' => 'NOT writable']],
        ])
        // globals_get has no fields parameter — the remediation must not
        // fabricate one (the entries/terms message does, honestly, for them).
        ->assertHasErrors(['field footer_text is a truncated preview object, not raw content — fetch the current raw value from globals_get and send that back'])
        ->assertDontSee('fields:');
});

it('reports a listener-cancelled save instead of claiming success', function () {
    Fixtures::site();
    Fixtures::settings();

    // Approval-workflow addons cancel saves by returning false from
    // GlobalVariablesSaving; Variables::save() then returns false.
    Event::listen(GlobalVariablesSaving::class, fn () => false);

    Server::actingAs(Fixtures::makeUser('edit settings globals'))
        ->tool(GlobalsUpdate::class, [
            'handle' => 'settings',
            'data' => ['site_name' => 'Nope'],
        ])
        ->assertHasErrors(['the save was cancelled by a listener — the global variables were not updated']);

    // Rehydrate from disk: the Stache array cache aliases in-request
    // instances, and GlobalSet::localizations() ALSO Blink-caches the
    // mutated Variables (busted only by a successful save) — clear both.
    Stache::clear();
    Blink::flush();

    expect(GlobalSet::findByHandle('settings')->in('en')->data()->get('site_name'))
        ->toBe('Acme');
});

it('reports not-found instead of erroring when an exposed set cannot be fetched', function () {
    Fixtures::site();
    Fixtures::settings();

    // Stache index/item drift: the exposure check sees the handle in
    // GlobalSet::all() while findByHandle() comes back null (e.g. a deploy
    // deleted the set under a warm cache). A proxied partial stubs only the
    // fetch — everything else forwards to the real repository.
    $real = app(GlobalRepository::class);
    $mock = Mockery::mock($real);
    $mock->shouldReceive('findByHandle')->with('settings')->andReturnNull();
    GlobalSet::swap($mock);

    Server::actingAs(Fixtures::makeSuper())
        ->tool(GlobalsUpdate::class, [
            'handle' => 'settings',
            'data' => ['site_name' => 'X'],
        ])
        ->assertHasErrors(["global 'settings' not found — available: settings"]);
});

it('denies updating without the edit permission, naming it', function () {
    Fixtures::site();
    Fixtures::settings();

    $user = Fixtures::makeUser(); // 'access mcp' only

    Server::actingAs($user)
        ->tool(GlobalsUpdate::class, [
            'handle' => 'settings',
            'data' => ['site_name' => 'X'],
        ])
        ->assertHasErrors(["requires 'edit settings globals' — grant it to a role of {$user->email()} in the Control Panel"]);
});

it('denies a localized write without access to that site', function () {
    Fixtures::multisite();
    Fixtures::settings();

    GlobalSet::findByHandle('settings')->sites(['en', 'de'])->save();

    $user = Fixtures::makeUser('edit settings globals'); // no de access

    Server::actingAs($user)
        ->tool(GlobalsUpdate::class, [
            'handle' => 'settings',
            'data' => ['site_name' => 'Acme DE'],
            'site' => 'de',
        ])
        ->assertHasErrors(["requires 'access de site' — grant it to a role of {$user->email()} in the Control Panel"]);
});

it('is hidden when the server is read-only', function () {
    Fixtures::site();
    Fixtures::settings();

    config(['statamic.mcp.read_only' => true]);

    // Either the registration gate (shouldRegister) or the in-handler
    // re-check rejects the call — both are errors, which is all that matters.
    Server::actingAs(Fixtures::makeSuper())
        ->tool(GlobalsUpdate::class, [
            'handle' => 'settings',
            'data' => ['site_name' => 'X'],
        ])
        ->assertHasErrors();

    expect(GlobalSet::findByHandle('settings')->in('en')->data()->get('site_name'))
        ->toBe('Acme');
});

function makeThemeGlobal(): void
{
    Fixtures::assetContainer('images');

    Storage::disk('images')->put('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>');
    Storage::disk('images')->put('acme.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>');

    Blueprint::makeFromFields([
        'logo' => ['type' => 'assets', 'container' => 'images', 'max_files' => 1],
        'menu_position' => ['type' => 'text'],
    ])->setHandle('theme')->setNamespace('globals')->save();

    $set = GlobalSet::make('theme')->title('Theme');
    $set->save();

    // What the CP writes for a single-file asset field.
    $set->makeLocalization('en')->data(['logo' => 'logo.svg', 'menu_position' => 'left'])->save();
}

it('stores a single-file asset as a plain string, the way the CP does', function (mixed $logo) {
    Fixtures::site();
    makeThemeGlobal();

    Server::actingAs(Fixtures::makeUser('edit theme globals'))
        ->tool(GlobalsUpdate::class, ['handle' => 'theme', 'data' => ['logo' => $logo]])
        ->assertOk();

    Stache::clear();

    expect(GlobalSet::findByHandle('theme')->in('en')->get('logo'))->toBe('acme.svg');
})->with([
    'a path' => 'acme.svg',
    'a one-item list' => [['acme.svg']],
    'the asset id' => 'images::acme.svg',
]);

it('updates other variables when the CP saved a single-file asset', function () {
    Fixtures::site();
    makeThemeGlobal();

    Server::actingAs(Fixtures::makeUser('edit theme globals'))
        ->tool(GlobalsUpdate::class, ['handle' => 'theme', 'data' => ['menu_position' => 'center']])
        ->assertOk();

    Stache::clear();

    expect(GlobalSet::findByHandle('theme')->in('en')->data()->all())
        ->toEqual(['logo' => 'logo.svg', 'menu_position' => 'center']);
});

it('rejects an asset that does not exist in the field container', function () {
    Fixtures::site();
    makeThemeGlobal();

    Server::actingAs(Fixtures::makeUser('edit theme globals'))
        ->tool(GlobalsUpdate::class, ['handle' => 'theme', 'data' => ['logo' => 'missing.svg']])
        ->assertHasErrors(["asset 'missing.svg' not found in container 'images' (logo) — pass a path from assets_list or assets_upload"]);

    expect(GlobalSet::findByHandle('theme')->in('en')->get('logo'))->toBe('logo.svg');
});

it('merges into one set of a replicator variable by id', function () {
    Fixtures::site();
    Fixtures::settings();

    Blueprint::makeFromFields([
        'site_name' => ['type' => 'text'],
        'footer_blocks' => ['type' => 'replicator', 'sets' => ['main' => ['sets' => [
            'links' => ['fields' => [['handle' => 'heading', 'field' => ['type' => 'text']]]],
        ]]]],
    ])->setHandle('settings')->setNamespace('globals')->save();

    GlobalSet::findByHandle('settings')->in('en')->data([
        'site_name' => 'Acme',
        'footer_blocks' => [
            ['id' => 'link0001', 'type' => 'links', 'enabled' => true, 'heading' => 'Company'],
            ['id' => 'link0002', 'type' => 'links', 'enabled' => true, 'heading' => 'Legal'],
        ],
    ])->save();

    Server::actingAs(Fixtures::makeUser('edit settings globals'))
        ->tool(GlobalsUpdate::class, ['handle' => 'settings', 'data' => ['footer_blocks' => ['link0002' => ['heading' => 'Imprint']]]])
        ->assertOk();

    Stache::clear();

    expect(array_column(GlobalSet::findByHandle('settings')->in('en')->get('footer_blocks'), 'heading'))->toBe(['Company', 'Imprint']);

    Server::actingAs(Fixtures::makeUser('edit settings globals'))
        ->tool(GlobalsUpdate::class, ['handle' => 'settings', 'data' => ['footer_blocks' => ['nope0000' => ['heading' => 'x']]]])
        ->assertHasErrors(["no set with id 'nope0000' in footer_blocks — existing sets: link0001 (links), link0002 (links)"]);
});

it('finds a set nested in a set of a replicator variable by its id alone', function () {
    Fixtures::site();
    Fixtures::settings();

    Blueprint::makeFromFields([
        'site_name' => ['type' => 'text'],
        'footer_blocks' => ['type' => 'replicator', 'sets' => ['main' => ['sets' => [
            'column' => ['fields' => [
                ['handle' => 'heading', 'field' => ['type' => 'text']],
                ['handle' => 'links', 'field' => ['type' => 'replicator', 'sets' => ['main' => ['sets' => [
                    'link' => ['fields' => [['handle' => 'label', 'field' => ['type' => 'text']]]],
                ]]]]],
            ]],
        ]]]],
    ])->setHandle('settings')->setNamespace('globals')->save();

    GlobalSet::findByHandle('settings')->in('en')->data([
        'site_name' => 'Acme',
        'footer_blocks' => [
            ['id' => 'colm0001', 'type' => 'column', 'enabled' => true, 'heading' => 'Company', 'links' => [
                ['id' => 'link0001', 'type' => 'link', 'enabled' => true, 'label' => 'About'],
                ['id' => 'link0002', 'type' => 'link', 'enabled' => true, 'label' => 'Jobs'],
            ]],
        ],
    ])->save();

    Server::actingAs(Fixtures::makeUser('edit settings globals'))
        ->tool(GlobalsUpdate::class, ['handle' => 'settings', 'data' => ['footer_blocks' => ['link0002' => ['label' => 'Careers']]]])
        ->assertOk();

    Stache::clear();

    $column = GlobalSet::findByHandle('settings')->in('en')->get('footer_blocks')[0];

    expect($column['heading'])->toBe('Company')
        ->and(array_column($column['links'], 'label'))->toBe(['About', 'Careers']);
});
it('refuses a by-id patch on a set without a blueprint instead of storing it as is', function () {
    Fixtures::site();

    $footer = GlobalSet::make('footer')->title('Footer');
    $footer->save();
    $footer->in('en')->data(['links' => [['id' => 'link0001', 'type' => 'link', 'label' => 'Imprint']]])->save();

    Server::actingAs(Fixtures::makeUser('edit footer globals'))
        ->tool(GlobalsUpdate::class, ['handle' => 'footer', 'data' => ['links' => ['link0001' => ['label' => 'Legal']]]])
        ->assertHasErrors(['variable links is a list, and without a blueprint nothing says it holds sets to merge into by id — send the complete list']);

    expect(GlobalSet::findByHandle('footer')->in('en')->get('links'))->toBe([['id' => 'link0001', 'type' => 'link', 'label' => 'Imprint']]);
});

it('changes one piece of a markdown variable with find and replace', function () {
    Fixtures::site();

    Blueprint::makeFromFields(['notice' => ['type' => 'markdown']])->setHandle('banner')->setNamespace('globals')->save();

    $set = GlobalSet::make('banner')->title('Banner');
    $set->save();
    $set->makeLocalization('en')->data(['notice' => 'Closed on **Monday**'])->save();

    Server::actingAs(Fixtures::makeUser('edit banner globals'))
        ->tool(GlobalsUpdate::class, ['handle' => 'banner', 'data' => ['notice' => ['find' => 'Monday', 'replace' => 'Sunday']]])
        ->assertOk();

    Stache::clear();

    expect(GlobalSet::findByHandle('banner')->in('en')->get('notice'))->toBe('Closed on **Sunday**');
});

it('refuses find and replace on a global set without a blueprint', function () {
    Fixtures::site();

    $set = GlobalSet::make('banner')->title('Banner');
    $set->save();
    $set->makeLocalization('en')->data(['notice' => 'Closed on Monday'])->save();

    Server::actingAs(Fixtures::makeUser('edit banner globals'))
        ->tool(GlobalsUpdate::class, ['handle' => 'banner', 'data' => ['notice' => ['find' => 'Monday', 'replace' => 'Sunday']]])
        ->assertHasErrors(['variable notice takes {"find": "...", "replace": "..."} only on a global set with a blueprint, where its field type says it holds text — send its new value']);

    Stache::clear();

    expect(GlobalSet::findByHandle('banner')->in('en')->get('notice'))->toBe('Closed on Monday');
});

it('gives a new set a fresh id when its id is 0 or sent twice', function () {
    Fixtures::site();
    Fixtures::settings();

    Blueprint::makeFromFields([
        'site_name' => ['type' => 'text'],
        'footer_blocks' => ['type' => 'replicator', 'sets' => ['main' => ['sets' => [
            'links' => ['fields' => [['handle' => 'heading', 'field' => ['type' => 'text']]]],
        ]]]],
    ])->setHandle('settings')->setNamespace('globals')->save();

    Server::actingAs(Fixtures::makeUser('edit settings globals'))
        ->tool(GlobalsUpdate::class, ['handle' => 'settings', 'data' => ['footer_blocks' => [
            ['id' => 'same0001', 'type' => 'links', 'heading' => 'Company'],
            ['id' => 'same0001', 'type' => 'links', 'heading' => 'Legal'],
            ['id' => '0', 'type' => 'links', 'heading' => 'Help'],
            ['id' => 'keep0001', 'type' => 'links', 'heading' => 'Kept'],
        ]]])
        ->assertOk();

    Stache::clear();

    $ids = array_column(GlobalSet::findByHandle('settings')->in('en')->get('footer_blocks'), 'id');

    expect($ids)->toHaveCount(4)
        ->and(array_unique($ids))->toHaveCount(4)
        ->and($ids[3])->toBe('keep0001')
        ->and(array_intersect($ids, ['same0001', '0']))->toBe([]);
});

it('refuses to change a key the global set stores outside its blueprint', function () {
    Fixtures::site();
    Fixtures::settings();

    GlobalSet::findByHandle('settings')->in('en')->data(['site_name' => 'Acme', 'legacy_key' => 'old'])->save();

    Server::actingAs(Fixtures::makeUser('edit settings globals'))
        ->tool(GlobalsUpdate::class, ['handle' => 'settings', 'data' => ['legacy_key' => 'new']])
        ->assertHasErrors(['legacy_key: stored here, but not a blueprint field. The Control Panel never changes such a key, so send it back unchanged or leave it out of data']);

    expect(GlobalSet::findByHandle('settings')->in('en')->get('legacy_key'))->toBe('old');
});
