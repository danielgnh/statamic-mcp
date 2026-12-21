<?php

use Danielgnh\StatamicMcp\Server;
use Danielgnh\StatamicMcp\Tests\Support\Fixtures;
use Danielgnh\StatamicMcp\Tools\TermsGet;
use Danielgnh\StatamicMcp\Tools\TermsUpdate;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Laravel\Mcp\Request;
use Statamic\Events\TermSaving;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Entry;
use Statamic\Facades\Stache;
use Statamic\Facades\Taxonomy;
use Statamic\Facades\Term;

/**
 * @param  array<string, array<string, mixed>>  $fields
 */
function makeTopicsTaxonomy(array $fields = []): void
{
    tap(Taxonomy::make('topics')->title('Topics'))->save();

    Blueprint::makeFromFields([
        'title' => ['type' => 'text', 'validate' => 'required'],
        'description' => ['type' => 'textarea'],
        ...$fields,
    ])->setHandle('topic')->setNamespace('taxonomies.topics')->save();
}

it('shallow-merges data, preserving untouched top-level keys', function () {
    Fixtures::site();
    makeTopicsTaxonomy();

    Term::make()->taxonomy('topics')->slug('alpha')
        ->data(['title' => 'Alpha', 'description' => 'Old'])->save();

    $user = Fixtures::makeUser('edit topics terms');

    Server::actingAs($user)
        ->tool(TermsUpdate::class, ['id' => 'topics::alpha', 'data' => ['description' => 'New']])
        ->assertOk()
        ->assertSee('updated — live')
        ->assertDontSee('"data"');

    $fresh = Term::find('topics::alpha')->in('en');

    expect($fresh->data()->get('description'))->toBe('New')
        ->and($fresh->data()->get('title'))->toBe('Alpha')
        ->and($fresh->data()->get('updated_by'))->toBe($user->id()); // CP parity: updates carry updated_by/updated_at
});

it('stores an explicit null to clear an optional field', function () {
    Fixtures::site();
    makeTopicsTaxonomy();

    Term::make()->taxonomy('topics')->slug('alpha')
        ->data(['title' => 'Alpha', 'description' => 'Old'])->save();

    Server::actingAs(Fixtures::makeUser('edit topics terms'))
        ->tool(TermsUpdate::class, ['id' => 'topics::alpha', 'data' => ['description' => null]])
        ->assertOk();

    expect(Term::find('topics::alpha')->in('en')->data()->all())->toHaveKey('description', null);
});

it('rejects clearing a required field via merged validation', function () {
    Fixtures::site();
    makeTopicsTaxonomy();

    Term::make()->taxonomy('topics')->slug('alpha')->data(['title' => 'Alpha'])->save();

    Server::actingAs(Fixtures::makeUser('edit topics terms'))
        ->tool(TermsUpdate::class, ['id' => 'topics::alpha', 'data' => ['title' => null]])
        ->assertHasErrors()
        ->assertSee('validation failed');

    expect(Term::find('topics::alpha')->in('en')->data()->get('title'))->toBe('Alpha');
});

it('is a no-op when the merged result equals current data', function () {
    Fixtures::site();
    makeTopicsTaxonomy();

    Term::make()->taxonomy('topics')->slug('alpha')->data(['title' => 'Alpha'])->save();

    Server::actingAs(Fixtures::makeUser('edit topics terms'))
        ->tool(TermsUpdate::class, ['id' => 'topics::alpha', 'data' => ['title' => 'Alpha']])
        ->assertOk()
        ->assertSee('no-op — merged data equals current data; nothing saved');

    // Nothing was saved: a real save would have stamped updated_at/updated_by.
    expect(Term::find('topics::alpha')->in('en')->data()->has('updated_at'))->toBeFalse();
});

it('treats Statamic-managed metadata in the patch as no change', function () {
    Fixtures::site();
    makeTopicsTaxonomy();

    Term::make()->taxonomy('topics')->slug('alpha')->data(['title' => 'Alpha'])->save();

    // Stale copies of terms_get output may carry updated_at/updated_by —
    // stripped, never merged, never treated as a change.
    Server::actingAs(Fixtures::makeUser('edit topics terms'))
        ->tool(TermsUpdate::class, ['id' => 'topics::alpha', 'data' => ['title' => 'Alpha', 'updated_at' => 123, 'updated_by' => 'someone']])
        ->assertOk()
        ->assertSee('no-op — merged data equals current data; nothing saved');

    expect(Term::find('topics::alpha')->in('en')->data()->has('updated_at'))->toBeFalse();
});

it('rejects preview objects round-tripped from terms_get', function () {
    Fixtures::site();
    makeTopicsTaxonomy();

    Term::make()->taxonomy('topics')->slug('alpha')->data(['title' => 'Alpha'])->save();

    Server::actingAs(Fixtures::makeUser('edit topics terms'))
        ->tool(TermsUpdate::class, [
            'id' => 'topics::alpha',
            'data' => ['description' => ['__preview' => 'A long…', 'truncated' => true, 'note' => 'NOT writable']],
        ])
        ->assertHasErrors()
        ->assertSee('is a truncated preview object');
});

it('rejects unknown field keys with a did-you-mean hint', function () {
    Fixtures::site();
    makeTopicsTaxonomy();

    Term::make()->taxonomy('topics')->slug('alpha')->data(['title' => 'Alpha'])->save();

    Server::actingAs(Fixtures::makeUser('edit topics terms'))
        ->tool(TermsUpdate::class, ['id' => 'topics::alpha', 'data' => ['descriptoin' => 'x']])
        ->assertHasErrors(["unknown field descriptoin — valid handles: description, title — did you mean 'description' instead of 'descriptoin'?"]);
});

it('creates a site localization override transparently on first write', function () {
    Fixtures::multisite();
    makeTopicsTaxonomy();
    Taxonomy::findByHandle('topics')->sites(['en', 'de'])->save();

    Term::make()->taxonomy('topics')->slug('alpha')->data(['title' => 'Alpha'])->save();

    Server::actingAs(Fixtures::makeUser('edit topics terms', 'access de site'))
        ->tool(TermsUpdate::class, ['id' => 'topics::alpha', 'data' => ['title' => 'Alpha DE'], 'site' => 'de'])
        ->assertOk()
        ->assertSee('"site":"de"')
        ->assertSee('"localization":"created"');

    $term = Term::find('topics::alpha');

    expect($term->in('de')->data()->get('title'))->toBe('Alpha DE')
        ->and($term->in('en')->data()->get('title'))->toBe('Alpha'); // default site untouched
});

it('merges onto the existing site override bucket when one exists', function () {
    Fixtures::multisite();
    makeTopicsTaxonomy();
    Taxonomy::findByHandle('topics')->sites(['en', 'de'])->save();

    // No tap() chain here: single-argument tap returns a HigherOrderTapProxy,
    // which would silently reroute ->in('de')->data() to the default locale.
    $seed = Term::make()->taxonomy('topics')->slug('alpha')->data(['title' => 'Alpha']);
    $seed->in('de')->data(['title' => 'Alpha DE', 'description' => 'DE only']);
    $seed->save();

    Server::actingAs(Fixtures::makeUser('edit topics terms', 'access de site'))
        ->tool(TermsUpdate::class, ['id' => 'topics::alpha', 'data' => ['title' => 'Neu DE'], 'site' => 'de'])
        ->assertOk()
        ->assertSee('"localization":"amended"');

    $term = Term::find('topics::alpha');

    expect($term->in('de')->data()->get('title'))->toBe('Neu DE')
        ->and($term->in('de')->data()->get('description'))->toBe('DE only') // untouched override survives the merge
        ->and($term->in('en')->data()->get('title'))->toBe('Alpha');
});

it('denies updating without the edit permission', function () {
    Fixtures::site();
    makeTopicsTaxonomy();

    Term::make()->taxonomy('topics')->slug('alpha')->data(['title' => 'Alpha'])->save();

    $user = Fixtures::makeUser('view topics terms');

    Server::actingAs($user)
        ->tool(TermsUpdate::class, ['id' => 'topics::alpha', 'data' => ['title' => 'X']])
        ->assertHasErrors(["requires 'edit topics terms' — grant it to a role of {$user->email()} in the Control Panel"]);
});

it('denies a localized write without access to that site', function () {
    Fixtures::multisite();
    makeTopicsTaxonomy();
    Taxonomy::findByHandle('topics')->sites(['en', 'de'])->save();

    Term::make()->taxonomy('topics')->slug('alpha')->data(['title' => 'Alpha'])->save();

    $user = Fixtures::makeUser('edit topics terms'); // no 'access de site'

    Server::actingAs($user)
        ->tool(TermsUpdate::class, ['id' => 'topics::alpha', 'data' => ['title' => 'Nein'], 'site' => 'de'])
        ->assertHasErrors(["requires 'access de site' — grant it to a role of {$user->email()} in the Control Panel"]);

    expect(Term::find('topics::alpha')->in('de')->data()->all())->toBe([]);
});

it('changes the slug on the default site: new id, file moved, old id gone', function () {
    Fixtures::site();
    makeTopicsTaxonomy();

    Term::make()->taxonomy('topics')->slug('alpha')->data(['title' => 'Alpha'])->save();

    // Rehydrate from disk (fresh-process reality): a file-hydrated term has no
    // synced original state, so rename detection in the Stache store depends
    // on the tool syncing it BEFORE changing the slug (CP parity).
    Stache::store('terms')->store('topics')->forgetItem('en::alpha');

    Server::actingAs(Fixtures::makeUser('edit topics terms'))
        ->tool(TermsUpdate::class, ['id' => 'topics::alpha', 'data' => [], 'slug' => 'renamed'])
        ->assertOk()
        ->assertSee('"id":"topics::renamed"')
        ->assertSee('"previous_id":"topics::alpha"');

    // Rebuild the Stache from disk before asserting: the test-env array cache
    // stores live object references, so in-process lookups after a rename can
    // alias the mutated instance (production cache stores serialize).
    Stache::clear();

    expect(Term::find('topics::renamed'))->not->toBeNull()
        ->and(Term::find('topics::alpha'))->toBeNull() // the old id is gone — no orphaned duplicate file
        ->and(Term::query()->where('taxonomy', 'topics')->count())->toBe(1);
});

it('rewrites entry references to the renamed term', function () {
    Fixtures::site();
    Fixtures::tags();
    Fixtures::blog();

    Term::make()->taxonomy('tags')->slug('php')->data(['title' => 'PHP'])->save();

    $entry = tap(
        Entry::make()->collection('blog')->slug('post')->data(['title' => 'Post', 'topic' => 'php'])
    )->save();

    // Rehydrate the term from disk (fresh-process reality): a file-hydrated
    // term has no synced original state, so the reference rewrite below only
    // happens because the tool syncs it BEFORE renaming (CP parity).
    Stache::store('terms')->store('tags')->forgetItem('en::php');

    Server::actingAs(Fixtures::makeUser('edit tags terms'))
        ->tool(TermsUpdate::class, ['id' => 'tags::php', 'data' => [], 'slug' => 'php-lang'])
        ->assertOk()
        ->assertSee('"id":"tags::php-lang"');

    // Statamic's UpdateTermReferences listener (TermSaved) rewrites the
    // entry's term field — it keys off getOriginal('slug'), which only works
    // because the tool syncs original state before renaming.
    expect(Entry::find($entry->id())->get('topic'))->toBe('php-lang');
});

it('stores a localized slug override on a non-default site without changing the id', function () {
    Fixtures::multisite();
    makeTopicsTaxonomy(['slug' => ['type' => 'slug', 'localizable' => true]]);
    Taxonomy::findByHandle('topics')->sites(['en', 'de'])->save();

    Term::make()->taxonomy('topics')->slug('alpha')->data(['title' => 'Alpha'])->save();

    Server::actingAs(Fixtures::makeUser('edit topics terms', 'access de site'))
        ->tool(TermsUpdate::class, ['id' => 'topics::alpha', 'data' => [], 'slug' => 'alpha-de', 'site' => 'de'])
        ->assertOk()
        ->assertSee('"id":"topics::alpha"') // id keeps the default-site slug
        ->assertSee('"slug":"alpha-de"');

    $term = Term::find('topics::alpha');

    expect($term->in('de')->slug())->toBe('alpha-de')
        ->and($term->in('de')->data()->get('slug'))->toBe('alpha-de') // stored as a data override
        ->and($term->in('en')->slug())->toBe('alpha');
});

it('refuses a localized slug the Control Panel would drop on its next save', function (bool $hasBlueprintFile) {
    Fixtures::multisite();

    Taxonomy::make('topics')->title('Topics')->sites(['en', 'de'])->save();

    if ($hasBlueprintFile) {
        makeTopicsTaxonomy();
        Taxonomy::findByHandle('topics')->sites(['en', 'de'])->save();
    }

    Term::make()->taxonomy('topics')->slug('alpha')->data(['title' => 'Alpha'])->save();

    Server::actingAs(Fixtures::makeUser('edit topics terms', 'access de site'))
        ->tool(TermsUpdate::class, ['id' => 'topics::alpha', 'data' => ['title' => 'Alpha DE'], 'slug' => 'alpha-de', 'site' => 'de'])
        ->assertHasErrors([
            "slug is not localizable in blueprint 'topic'",
            'localizable: true',
            "rename the term in site 'en'",
            'omit slug',
        ]);

    expect(Term::find('topics::alpha')->in('de')->data()->all())->toBe([]);
})->with(['a blueprint without a slug field' => true, 'no blueprint file' => false]);

it('names the unlocalizable slug instead of suggesting another one when the slug is also taken', function () {
    Fixtures::multisite();
    makeTopicsTaxonomy();
    Taxonomy::findByHandle('topics')->sites(['en', 'de'])->save();

    Term::make()->taxonomy('topics')->slug('alpha')->data(['title' => 'Alpha'])->save();
    Term::make()->taxonomy('topics')->slug('beta')->data(['title' => 'Beta'])->save();

    Server::actingAs(Fixtures::makeUser('edit topics terms', 'access de site'))
        ->tool(TermsUpdate::class, ['id' => 'topics::beta', 'data' => [], 'slug' => 'alpha', 'site' => 'de'])
        ->assertHasErrors(["slug is not localizable in blueprint 'topic'"]);
});

it('still renames the term in the origin site when the slug is not localizable', function () {
    Fixtures::multisite();
    makeTopicsTaxonomy(['slug' => ['type' => 'slug', 'localizable' => false]]);
    Taxonomy::findByHandle('topics')->sites(['de', 'en'])->save();

    Term::make()->taxonomy('topics')->slug('alpha')->data(['title' => 'Alpha'])->save();

    Server::actingAs(Fixtures::makeUser('edit topics terms', 'access de site'))
        ->tool(TermsUpdate::class, ['id' => 'topics::alpha', 'data' => [], 'slug' => 'renamed', 'site' => 'de'])
        ->assertOk()
        ->assertSee('"id":"topics::renamed"');
});

it('keeps a term that already has a localized slug editable when the slug is not localizable', function () {
    Fixtures::multisite();
    makeTopicsTaxonomy();
    Taxonomy::findByHandle('topics')->sites(['en', 'de'])->save();

    $term = Term::make()->taxonomy('topics')->slug('alpha')->data(['title' => 'Alpha']);
    $term->in('de')->data(['title' => 'Alpha DE', 'slug' => 'Alpha-DE']);
    $term->save();

    $user = Fixtures::makeUser('edit topics terms', 'access de site');

    Server::actingAs($user)
        ->tool(TermsUpdate::class, ['id' => 'topics::alpha', 'data' => [], 'slug' => 'Alpha-DE', 'site' => 'de'])
        ->assertOk()
        ->assertSee('no-op');

    Server::actingAs($user)
        ->tool(TermsUpdate::class, ['id' => 'topics::alpha', 'data' => ['description' => 'Neu', 'slug' => 'Alpha-DE'], 'slug' => 'Alpha-DE', 'site' => 'de'])
        ->assertOk()
        ->assertSee('"slug":"Alpha-DE"');

    expect(Term::find('topics::alpha')->in('de')->data()->only(['title', 'slug', 'description'])->all())
        ->toBe(['title' => 'Alpha DE', 'slug' => 'Alpha-DE', 'description' => 'Neu']);
});

it('lets a site that stores an old copy of the slug follow a rename when the slug is not localizable', function () {
    Fixtures::multisite();
    makeTopicsTaxonomy();
    Taxonomy::findByHandle('topics')->sites(['en', 'de'])->save();

    $term = Term::make()->taxonomy('topics')->slug('alpha')->data(['title' => 'Alpha']);
    $term->in('de')->data(['title' => 'Alpha DE', 'slug' => 'alpha']);
    $term->save();

    $user = Fixtures::makeUser('edit topics terms', 'access en site', 'access de site');

    Server::actingAs($user)
        ->tool(TermsUpdate::class, ['id' => 'topics::alpha', 'data' => [], 'slug' => 'renamed'])
        ->assertOk();

    Server::actingAs($user)
        ->tool(TermsUpdate::class, ['id' => 'topics::renamed', 'data' => [], 'slug' => 'other', 'site' => 'de'])
        ->assertHasErrors(["pass 'renamed' to use the slug of site 'en'"]);

    Server::actingAs($user)
        ->tool(TermsUpdate::class, ['id' => 'topics::renamed', 'data' => [], 'slug' => 'renamed', 'site' => 'de'])
        ->assertOk();

    expect(Term::find('topics::renamed')->in('de')->slug())->toBe('renamed');
});

it('round-trips the terms_get bucket after a localized slug rename', function () {
    Fixtures::multisite();
    makeTopicsTaxonomy(['slug' => ['type' => 'slug', 'localizable' => true]]);
    Taxonomy::findByHandle('topics')->sites(['en', 'de'])->save();

    Term::make()->taxonomy('topics')->slug('alpha')->data(['title' => 'Alpha'])->save();

    $user = Fixtures::makeUser('edit topics terms', 'access de site');

    // Localized rename: vendor stores the de slug as a data['slug'] override,
    // so the round-trippable bucket terms_get returns now CONTAINS slug.
    Server::actingAs($user)
        ->tool(TermsUpdate::class, ['id' => 'topics::alpha', 'data' => ['title' => 'Alpha DE'], 'slug' => 'alpha-de', 'site' => 'de'])
        ->assertOk();

    // The reviewer's probe: read the de bucket (the terms_get raw shape,
    // slug override included), change one field, send it straight back.
    $bucket = Term::find('topics::alpha')->in('de')->data()->except(['updated_at', 'updated_by'])->all();

    expect($bucket)->toHaveKey('slug', 'alpha-de');

    Server::actingAs($user)
        ->tool(TermsUpdate::class, ['id' => 'topics::alpha', 'data' => [...$bucket, 'description' => 'Neu'], 'site' => 'de'])
        ->assertOk();

    $fresh = Term::find('topics::alpha')->in('de');

    expect($fresh->slug())->toBe('alpha-de') // the override survived the round-trip
        ->and($fresh->data()->get('description'))->toBe('Neu');
});

it('rejects a differing slug inside data with a targeted remedy', function () {
    Fixtures::site();
    makeTopicsTaxonomy();

    Term::make()->taxonomy('topics')->slug('alpha')->data(['title' => 'Alpha'])->save();

    Server::actingAs(Fixtures::makeUser('edit topics terms'))
        ->tool(TermsUpdate::class, ['id' => 'topics::alpha', 'data' => ['slug' => 'other']])
        ->assertHasErrors(['pass slug as a top-level parameter, not inside data']);

    expect(Term::find('topics::other'))->toBeNull();
});

it('rejects a rename that collides with an existing term', function () {
    Fixtures::site();
    makeTopicsTaxonomy();

    Term::make()->taxonomy('topics')->slug('alpha')->data(['title' => 'Alpha'])->save();
    Term::make()->taxonomy('topics')->slug('beta')->data(['title' => 'Beta'])->save();

    Server::actingAs(Fixtures::makeUser('edit topics terms'))
        ->tool(TermsUpdate::class, ['id' => 'topics::alpha', 'data' => [], 'slug' => 'Beta'])
        ->assertHasErrors(["term 'beta' already exists in taxonomy 'topics' — pick another slug"]);

    expect(Term::find('topics::alpha'))->not->toBeNull()
        ->and(Term::find('topics::beta')->in('en')->data()->get('title'))->toBe('Beta'); // nothing overwritten
});

it('reports a listener-cancelled save instead of claiming success', function () {
    Fixtures::site();
    makeTopicsTaxonomy();

    Term::make()->taxonomy('topics')->slug('alpha')->data(['title' => 'Alpha'])->save();

    // Approval-workflow addons cancel saves by returning false from
    // TermSaving; Term::save() then returns false.
    Event::listen(TermSaving::class, fn () => false);

    Server::actingAs(Fixtures::makeUser('edit topics terms'))
        ->tool(TermsUpdate::class, ['id' => 'topics::alpha', 'data' => ['title' => 'Nope']])
        ->assertHasErrors(['the save was cancelled by a listener — the term was not updated']);

    // Rehydrate from disk: the array cache aliases the in-request instance
    // (mutated before the cancelled save); the persisted term is untouched.
    Stache::clear();

    expect(Term::find('topics::alpha')->in('en')->data()->get('title'))->toBe('Alpha');
});

it('is hidden when the server is read-only', function () {
    Fixtures::site();
    makeTopicsTaxonomy();

    Term::make()->taxonomy('topics')->slug('alpha')->data(['title' => 'Alpha'])->save();

    config(['statamic.mcp.read_only' => true]);

    // Either the registration gate (shouldRegister) or the in-handler
    // re-check rejects the call — both are errors, which is all that matters.
    Server::actingAs(Fixtures::makeSuper())
        ->tool(TermsUpdate::class, ['id' => 'topics::alpha', 'data' => ['title' => 'Nope']])
        ->assertHasErrors();

    expect(Term::find('topics::alpha')->in('en')->data()->get('title'))->toBe('Alpha');
});

it('stores a single-file asset as a plain string', function () {
    Fixtures::site();
    Fixtures::assetContainer('images');

    Storage::disk('images')->put('php.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>');

    tap(Taxonomy::make('topics')->title('Topics'))->save();

    Blueprint::makeFromFields([
        'title' => ['type' => 'text', 'validate' => 'required'],
        'icon' => ['type' => 'assets', 'container' => 'images', 'max_files' => 1],
    ])->setHandle('topic')->setNamespace('taxonomies.topics')->save();

    Term::make()->taxonomy('topics')->slug('php')->data(['title' => 'PHP'])->save();

    Server::actingAs(Fixtures::makeUser('edit topics terms'))
        ->tool(TermsUpdate::class, ['id' => 'topics::php', 'data' => ['icon' => ['php.svg']]])
        ->assertOk();

    expect(Term::find('topics::php')->value('icon'))->toBe('php.svg');
});

it('takes back what terms_get returned in a taxonomy with several blueprints', function () {
    Fixtures::site();
    makeTopicsTaxonomy();

    Blueprint::makeFromFields(['title' => ['type' => 'text', 'validate' => 'required']])
        ->setHandle('category')->setNamespace('taxonomies.topics')->save();

    Term::make()->taxonomy('topics')->blueprint('topic')->slug('alpha')->data(['title' => 'Alpha'])->save();

    $this->actingAs(Fixtures::makeUser('view topics terms'));

    $got = json_decode((string) (new TermsGet)->handle(new Request(['id' => 'topics::alpha']))->content(), true);

    Server::actingAs(Fixtures::makeUser('edit topics terms'))
        ->tool(TermsUpdate::class, ['id' => 'topics::alpha', 'data' => $got['data']])
        ->assertOk()
        ->assertSee('no-op');
});

it('merges into one set of a replicator field by id', function () {
    Fixtures::site();

    tap(Taxonomy::make('topics')->title('Topics'))->save();

    Blueprint::makeFromFields([
        'title' => ['type' => 'text', 'validate' => 'required'],
        'blocks' => ['type' => 'replicator', 'sets' => ['main' => ['sets' => [
            'text' => ['fields' => [['handle' => 'text', 'field' => ['type' => 'textarea']]]],
        ]]]],
    ])->setHandle('topic')->setNamespace('taxonomies.topics')->save();

    Term::make()->taxonomy('topics')->slug('alpha')->data(['title' => 'Alpha', 'blocks' => [
        ['id' => 'text0001', 'type' => 'text', 'enabled' => true, 'text' => 'First'],
        ['id' => 'text0002', 'type' => 'text', 'enabled' => true, 'text' => 'Second'],
    ]])->save();

    Server::actingAs(Fixtures::makeUser('edit topics terms'))
        ->tool(TermsUpdate::class, ['id' => 'topics::alpha', 'data' => ['blocks' => ['text0002' => ['text' => 'Second, edited']]]])
        ->assertOk();

    expect(array_column(Term::find('topics::alpha')->in('en')->get('blocks'), 'text'))->toBe(['First', 'Second, edited']);
});

it('refuses a list that names rows sharing an id by that id alone, instead of emptying them', function () {
    Fixtures::site();

    tap(Taxonomy::make('topics')->title('Topics'))->save();

    Blueprint::makeFromFields([
        'title' => ['type' => 'text', 'validate' => 'required'],
        'facts' => ['type' => 'grid', 'fields' => [['handle' => 'label', 'field' => ['type' => 'text']]]],
    ])->setHandle('topic')->setNamespace('taxonomies.topics')->save();

    $rows = [['id' => 'dupe0001', 'label' => 'Rooms'], ['id' => 'dupe0001', 'label' => 'Baths'], ['id' => 'row00003', 'label' => 'Garage']];

    Term::make()->taxonomy('topics')->slug('alpha')->data(['title' => 'Alpha', 'facts' => $rows])->save();

    Server::actingAs(Fixtures::makeUser('edit topics terms'))
        ->tool(TermsUpdate::class, ['id' => 'topics::alpha', 'data' => ['facts' => [['id' => 'row00003'], ['id' => 'dupe0001'], ['id' => 'dupe0001']]]])
        ->assertHasErrors(["id 'dupe0001' is shared by 2 rows in facts"]);

    expect(Term::find('topics::alpha')->in('en')->get('facts'))->toBe($rows);
});

it('merges into a set of a bard field by id', function () {
    Fixtures::site();

    tap(Taxonomy::make('topics')->title('Topics'))->save();

    Blueprint::makeFromFields([
        'title' => ['type' => 'text', 'validate' => 'required'],
        'body' => ['type' => 'bard', 'sets' => ['main' => ['sets' => [
            'quote' => ['fields' => [['handle' => 'text', 'field' => ['type' => 'text']]]],
        ]]]],
    ])->setHandle('topic')->setNamespace('taxonomies.topics')->save();

    $paragraph = ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Intro']]];

    Term::make()->taxonomy('topics')->slug('alpha')->data(['title' => 'Alpha', 'body' => [
        $paragraph,
        ['type' => 'set', 'attrs' => ['id' => 'quot0001', 'values' => ['type' => 'quote', 'text' => 'First']]],
    ]])->save();

    Server::actingAs(Fixtures::makeUser('edit topics terms'))
        ->tool(TermsUpdate::class, ['id' => 'topics::alpha', 'data' => ['body' => ['quot0001' => ['text' => 'First, edited']]]])
        ->assertOk();

    expect(Term::find('topics::alpha')->in('en')->get('body'))->toBe([
        $paragraph,
        ['type' => 'set', 'attrs' => ['id' => 'quot0001', 'values' => ['type' => 'quote', 'text' => 'First, edited']]],
    ]);
});
it('changes one piece of a textarea with find and replace', function () {
    Fixtures::site();
    makeTopicsTaxonomy();

    Term::make()->taxonomy('topics')->slug('alpha')->data(['title' => 'Alpha', 'description' => 'Old words stay here'])->save();

    Server::actingAs(Fixtures::makeUser('edit topics terms'))
        ->tool(TermsUpdate::class, ['id' => 'topics::alpha', 'data' => ['description' => ['find' => 'Old', 'replace' => 'New']]])
        ->assertOk();

    expect(Term::find('topics::alpha')->in('en')->data()->get('description'))->toBe('New words stay here');
});

it('gives a new set a fresh id when its id is 0 or sent twice', function () {
    Fixtures::site();

    tap(Taxonomy::make('topics')->title('Topics'))->save();

    Blueprint::makeFromFields([
        'title' => ['type' => 'text', 'validate' => 'required'],
        'blocks' => ['type' => 'replicator', 'sets' => ['main' => ['sets' => [
            'text' => ['fields' => [['handle' => 'text', 'field' => ['type' => 'textarea']]]],
        ]]]],
    ])->setHandle('topic')->setNamespace('taxonomies.topics')->save();

    Term::make()->taxonomy('topics')->slug('alpha')->data(['title' => 'Alpha', 'blocks' => [
        ['id' => 'text0001', 'type' => 'text', 'enabled' => true, 'text' => 'First'],
    ]])->save();

    Server::actingAs(Fixtures::makeUser('edit topics terms'))
        ->tool(TermsUpdate::class, ['id' => 'topics::alpha', 'data' => ['blocks' => [
            ['id' => 'text0001'],
            ['id' => 'same0001', 'type' => 'text', 'text' => 'One'],
            ['id' => 'same0001', 'type' => 'text', 'text' => 'Two'],
            ['id' => '0', 'type' => 'text', 'text' => 'Zero'],
        ]]])
        ->assertOk();

    $ids = array_column(Term::find('topics::alpha')->in('en')->get('blocks'), 'id');

    expect($ids)->toHaveCount(4)
        ->and(array_unique($ids))->toHaveCount(4)
        ->and($ids[0])->toBe('text0001')
        ->and(array_intersect($ids, ['same0001', '0']))->toBe([]);
});

it('does not mistake a null-clear of an empty-string value for a no-op', function () {
    Fixtures::site();
    makeTopicsTaxonomy();

    $term = tap(Term::make()->taxonomy('topics')->slug('php')->data(['title' => 'PHP', 'description' => '']))->save();

    Server::actingAs(Fixtures::makeSuper())
        ->tool(TermsUpdate::class, ['id' => $term->id(), 'data' => ['description' => null]])
        ->assertOk()
        ->assertSee('updated — live');
});

it('refuses a localized slug another term has in that site, as the Control Panel does', function () {
    Fixtures::multisite();

    Taxonomy::make('topics')->title('Topics')->sites(['en', 'de'])->save();
    Blueprint::makeFromFields(['title' => ['type' => 'text'], 'slug' => ['type' => 'slug', 'localizable' => true]])->setHandle('topic')->setNamespace('taxonomies.topics')->save();

    Term::make()->taxonomy('topics')->slug('alpha')->data(['title' => 'Alpha'])->save();
    Term::make()->taxonomy('topics')->slug('beta')->data(['title' => 'Beta'])->save();

    $user = Fixtures::makeUser('edit topics terms', 'access de site', 'access en site');

    Server::actingAs($user)
        ->tool(TermsUpdate::class, ['id' => 'topics::beta', 'site' => 'de', 'slug' => 'alpha', 'data' => []])
        ->assertHasErrors(["term 'alpha' already exists in taxonomy 'topics'"]);

    expect(Term::find('topics::beta')->in('de')->slug())->toBe('beta');

    Server::actingAs($user)
        ->tool(TermsUpdate::class, ['id' => 'topics::beta', 'site' => 'de', 'slug' => 'beta-de', 'data' => []])
        ->assertOk()
        ->assertSee('"slug":"beta-de"');

    Server::actingAs($user)
        ->tool(TermsUpdate::class, ['id' => 'topics::beta', 'site' => 'de', 'slug' => 'beta', 'data' => []])
        ->assertOk()
        ->assertSee('"slug":"beta"');
});

it('allows a localized slug another term only has in another site, as the Control Panel does', function () {
    Fixtures::multisite();

    Taxonomy::make('topics')->title('Topics')->sites(['en', 'de'])->save();
    Blueprint::makeFromFields(['title' => ['type' => 'text'], 'slug' => ['type' => 'slug', 'localizable' => true]])->setHandle('topic')->setNamespace('taxonomies.topics')->save();

    Term::make()->taxonomy('topics')->slug('alpha')->data(['title' => 'Alpha'])->save();
    Term::make()->taxonomy('topics')->slug('beta')->data(['title' => 'Beta'])->save();

    $user = Fixtures::makeUser('edit topics terms', 'access de site', 'access en site');

    Server::actingAs($user)
        ->tool(TermsUpdate::class, ['id' => 'topics::alpha', 'site' => 'de', 'slug' => 'alpha-de', 'data' => []])
        ->assertOk();

    Server::actingAs($user)
        ->tool(TermsUpdate::class, ['id' => 'topics::beta', 'site' => 'de', 'slug' => 'alpha', 'data' => []])
        ->assertOk()
        ->assertSee('"slug":"alpha"');
});

it('refuses to change a key the term stores outside its blueprint', function () {
    Fixtures::site();
    Fixtures::tags();

    Term::make()->taxonomy('tags')->slug('php')->in('en')->data(['title' => 'PHP', 'template' => 'tags/show'])->save();

    Server::actingAs(Fixtures::makeUser('edit tags terms'))
        ->tool(TermsUpdate::class, ['id' => 'tags::php', 'data' => ['template' => 'statamic::auth.login']])
        ->assertHasErrors(['template: stored here, but not a blueprint field. The Control Panel never changes such a key, so send it back unchanged or leave it out of data']);

    expect(Term::find('tags::php')->in('en')->get('template'))->toBe('tags/show');
});
