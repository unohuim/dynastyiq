<?php

declare(strict_types=1);

use App\Models\League;
use App\Models\MemberProfile;
use App\Models\Membership;
use App\Models\MembershipTier;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

/** Create an enabled community with deterministic, organization-scoped fixtures. */
function createCommunityUserPair(): array
{
    $user = User::factory()->create();
    $organization = Organization::create([
        'name' => 'Test Community',
        'short_name' => 'Test',
        'slug' => 'test-community-'.$user->id,
        'settings' => ['creator_tools' => true],
        'owner_user_id' => $user->id,
    ]);
    $user->organizations()->attach($organization->id);

    return [$user, $organization];
}

/** Save a membership without invoking any provider. */
function communityUiMember(Organization $organization, string $name, ?string $provider = null): Membership
{
    $profile = MemberProfile::create([
        'organization_id' => $organization->id,
        'email' => strtolower(str_replace(' ', '-', $name)).'@example.test',
        'display_name' => $name,
        'metadata' => [],
    ]);

    return Membership::create([
        'organization_id' => $organization->id,
        'member_profile_id' => $profile->id,
        'provider' => $provider,
        'status' => 'active',
        'metadata' => [],
    ]);
}

beforeEach(function (): void {
    $this->travelTo(now()->setDate(2026, 12, 18)->startOfDay());
    fake()->seed(320);
    Http::preventStrayRequests();
});

it('redirects guests away from the workspace', function (): void {
    $this->get(route('communities.index'))->assertRedirect(route('login'));
});

it('denies users without community navigation access', function (): void {
    $this->actingAs(User::factory()->create())->get(route('communities.index'))->assertForbidden();
});

it('renders the standard Inertia communities page for a member', function (): void {
    [$user, $organization] = createCommunityUserPair();
    $this->actingAs($user)->get(route('communities.index'))->assertInertia(fn (Assert $page) => $page
        ->component('Communities/Index')->where('activeCommunity.id', $organization->id));
});

it('lists only communities belonging to the signed in user', function (): void {
    [$user, $organization] = createCommunityUserPair();
    createCommunityUserPair();
    $this->actingAs($user)->get(route('communities.index'))->assertInertia(fn (Assert $page) => $page
        ->has('communities', 1)->where('communities.0.id', $organization->id));
});

it('omits disabled communities from the picker', function (): void {
    [$user, $organization] = createCommunityUserPair();
    $organization->update(['settings' => null]);
    $this->actingAs($user)->get(route('communities.index'))->assertInertia(fn (Assert $page) => $page
        ->has('communities', 0)->where('activeCommunity', null)->has('initialMembers.data', 0));
});

it('does not expose another organizations members when none are enabled', function (): void {
    [$user, $organization] = createCommunityUserPair();
    [, $other] = createCommunityUserPair();
    communityUiMember($other, 'Private Member');
    $organization->update(['settings' => null]);
    $this->actingAs($user)->get(route('communities.index'))->assertInertia(fn (Assert $page) => $page
        ->has('initialMembers.data', 0)->has('initialTiers', 0)->has('leagues', 0)->has('endpoints', 0));
});

it('uses the selected authorized community', function (): void {
    [$user, $first] = createCommunityUserPair();
    [, $second] = createCommunityUserPair();
    $user->organizations()->attach($second->id);
    $this->actingAs($user)->get(route('communities.index', ['active' => $second->id]))
        ->assertInertia(fn (Assert $page) => $page->where('activeCommunity.id', $second->id));
});

it('ignores an unauthorized active community identifier', function (): void {
    [$user, $organization] = createCommunityUserPair();
    [, $other] = createCommunityUserPair();
    $this->actingAs($user)->get(route('communities.index', ['active' => $other->id]))
        ->assertInertia(fn (Assert $page) => $page->where('activeCommunity.id', $organization->id));
});

it('respects the existing session selection', function (): void {
    [$user] = createCommunityUserPair();
    [, $second] = createCommunityUserPair();
    $user->organizations()->attach($second->id);
    $this->withSession(['active_organization_id' => $second->id])->actingAs($user)
        ->get(route('communities.index'))->assertInertia(fn (Assert $page) => $page->where('activeCommunity.id', $second->id));
});

it('preserves ten member pagination on initial load', function (): void {
    [$user, $organization] = createCommunityUserPair();
    foreach (range(1, 12) as $index) {
        communityUiMember($organization, 'Member '.$index, 'discord');
    }
    $this->actingAs($user)->get(route('communities.index'))->assertInertia(fn (Assert $page) => $page
        ->has('initialMembers.data', 10)->where('initialMembers.meta.total', 12));
});

it('counts all memberships rather than only the first page', function (): void {
    [$user, $organization] = createCommunityUserPair();
    foreach (range(1, 12) as $index) {
        communityUiMember($organization, 'Discord '.$index, 'discord');
    }
    communityUiMember($organization, 'Patreon Member', 'patreon');
    communityUiMember($organization, 'Manual Member');
    $this->actingAs($user)->get(route('communities.index'))->assertInertia(fn (Assert $page) => $page
        ->where('membershipProviderCounts', ['discord' => 12, 'patreon' => 1, 'other' => 1]));
});

it('does not count memberships from an unselected community', function (): void {
    [$user] = createCommunityUserPair();
    [, $other] = createCommunityUserPair();
    communityUiMember($other, 'Other Discord', 'discord');
    $this->actingAs($user)->get(route('communities.index'))->assertInertia(fn (Assert $page) => $page
        ->where('membershipProviderCounts.discord', 0)->has('initialMembers.data', 0));
});

it('returns only the selected community tiers', function (): void {
    [$user, $organization] = createCommunityUserPair();
    [, $other] = createCommunityUserPair();
    foreach ([$organization, $other] as $row) {
        MembershipTier::create(['organization_id' => $row->id, 'name' => $row->name, 'amount_cents' => 500, 'currency' => 'USD']);
    }
    $this->actingAs($user)->get(route('communities.index'))->assertInertia(fn (Assert $page) => $page
        ->has('initialTiers', 1)->where('initialTiers.0.organization_id', $organization->id));
});

it('does not serialize organization settings into page props', function (): void {
    [$user, $organization] = createCommunityUserPair();
    $organization->update(['settings' => ['creator_tools' => true, 'private_token' => 'never-public']]);
    $response = $this->actingAs($user)->get(route('communities.index'));
    $response->assertDontSee('never-public')->assertInertia(fn (Assert $page) => $page->missing('activeCommunity.settings'));
});

it('keeps edit controls unavailable to an ordinary member', function (): void {
    [$user] = createCommunityUserPair();
    $this->actingAs($user)->get(route('communities.index'))->assertInertia(fn (Assert $page) => $page->where('canEdit', false));
});

it('preserves the existing privileged edit gate', function (): void {
    [$user] = createCommunityUserPair();
    Gate::define('refresh-leagues', fn (User $actor): bool => $actor->id === $user->id);
    $this->actingAs($user)->get(route('communities.index'))->assertInertia(fn (Assert $page) => $page->where('canEdit', true));
});

it('keeps action endpoints scoped to the selected organization', function (): void {
    [$user, $organization] = createCommunityUserPair();
    $this->actingAs($user)->get(route('communities.index'))->assertInertia(fn (Assert $page) => $page
        ->where('endpoints.members', route('communities.members.index', $organization, false))
        ->where('endpoints.tiers', route('communities.tiers.index', $organization, false))
        ->where('endpoints.settings', route('organizations.settings.update', $organization, false)));
});

it('does not make provider requests just to render the workspace', function (): void {
    [$user] = createCommunityUserPair();
    $this->actingAs($user)->get(route('communities.index'))->assertOk();
    Http::assertNothingSent();
});

it('round trips a saved tier through the Inertia workspace', function (): void {
    [$user, $organization] = createCommunityUserPair();
    $this->actingAs($user)->postJson(route('communities.tiers.store', $organization), [
        'name' => 'Supporter', 'amount_cents' => 500, 'currency' => 'USD', 'is_active' => true,
    ])->assertSuccessful();
    $this->assertDatabaseHas('membership_tiers', ['organization_id' => $organization->id, 'name' => 'Supporter']);
    $this->get(route('communities.index'))->assertInertia(fn (Assert $page) => $page->where('initialTiers.0.name', 'Supporter'));
});

it('rejects another organization on the existing member read endpoint', function (): void {
    [$user] = createCommunityUserPair();
    [, $other] = createCommunityUserPair();
    $this->actingAs($user)->getJson(route('communities.members.index', $other))->assertForbidden();
});

it('serves structured draft rows without a Blade live panel', function (): void {
    [$user, $organization] = createCommunityUserPair();
    $league = League::create(['name' => 'Local League', 'sport' => 'hockey']);
    $organization->leagues()->attach($league->id);
    $this->actingAs($user)->getJson(route('community.leagues.draft-summary', [$organization->id, $league->id, 'structured' => 1]))
        ->assertOk()->assertJsonPath('live_html', null)->assertJsonPath('drafting.empty_text', 'No Fantrax draft connected.');
});

it('retains the legacy draft HTML for unmigrated consumers', function (): void {
    [$user, $organization] = createCommunityUserPair();
    $league = League::create(['name' => 'Local League', 'sport' => 'hockey']);
    $organization->leagues()->attach($league->id);
    $this->actingAs($user)->getJson(route('community.leagues.draft-summary', [$organization->id, $league->id]))
        ->assertOk()->assertJsonPath('drafting', null)->assertJsonStructure(['live_html', 'summary', 'active_round_index']);
});

it('denies structured drafts for an unrelated organization', function (): void {
    [$user] = createCommunityUserPair();
    [, $other] = createCommunityUserPair();
    $league = League::create(['name' => 'Local League', 'sport' => 'hockey']);
    $other->leagues()->attach($league->id);
    $this->actingAs($user)->getJson(route('community.leagues.draft-summary', [$other->id, $league->id, 'structured' => 1]))->assertNotFound();
});

it('denies structured drafts for a league not attached to the community', function (): void {
    [$user, $organization] = createCommunityUserPair();
    $league = League::create(['name' => 'Local League', 'sport' => 'hockey']);
    $this->actingAs($user)->getJson(route('community.leagues.draft-summary', [$organization->id, $league->id, 'structured' => 1]))->assertNotFound();
});
