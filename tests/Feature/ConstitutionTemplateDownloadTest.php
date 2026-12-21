<?php

declare(strict_types=1);

use App\Http\Middleware\GlobalFreshInstallGuard;
use App\Models\User;
use App\Services\NhlTeamLines;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

beforeEach(function (): void {
    fake()->seed(20261221);
    $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-21 12:00:00 UTC'));
    // Installation readiness is unchanged; isolate the new public file contract.
    $this->withoutMiddleware(GlobalFreshInstallGuard::class);
    Bus::fake();
    Http::preventStrayRequests();
    $this->url = route('tools.commish.constitution-template');
    $this->path = base_path('docs/commissioner/dynasty-league-constitution-template.docx');
    $this->filename = 'DynastyIQ-Dynasty-League-Constitution.docx';
    $this->mime = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
});

afterEach(function (): void {
    $this->travelBack();
});

it('lets guests download the constitution without signing in', function (): void {
    $this->get($this->url)->assertOk()->assertDownload($this->filename);
});

it('lets ordinary members download without a community league or Discord connection', function (): void {
    $this->actingAs(User::factory()->create());
    $this->get($this->url)->assertOk()->assertDownload($this->filename);
});

it('returns a file response rather than an HTML landing page', function (): void {
    expect($this->get($this->url)->baseResponse)->toBeInstanceOf(BinaryFileResponse::class);
});

it('uses the editable Word document MIME type', function (): void {
    $this->get($this->url)->assertHeader('Content-Type', $this->mime);
});

it('uses an attachment disposition and a readable download filename', function (): void {
    $response = $this->get($this->url)->assertDownload($this->filename);
    expect($response->headers->get('Content-Disposition'))->toStartWith('attachment;');
});

it('serves the fixed repository template rather than a generated replacement', function (): void {
    $response = $this->get($this->url)->assertOk();
    expect($response->baseResponse->getFile()->getRealPath())->toBe(realpath($this->path));
});

it('serves a nonempty Office package matching the approved artifact', function (): void {
    $response = $this->get($this->url)->assertOk();
    $bytes = file_get_contents($response->baseResponse->getFile()->getPathname());
    expect(substr($bytes, 0, 4))->toBe("PK\x03\x04");
    expect(hash('sha256', $bytes))->toBe(hash_file('sha256', $this->path));
});

it('provides the actual document length for browser download progress', function (): void {
    $this->get($this->url)->assertHeader('Content-Length', (string) filesize($this->path));
});

it('allows public caching for no more than the configured hour', function (): void {
    $response = $this->get($this->url);
    expect($response->headers->getCacheControlDirective('max-age'))->toEqual(3600);
    expect($response->headers->hasCacheControlDirective('public'))->toBeTrue();
});

it('disables browser MIME sniffing on the attachment', function (): void {
    $this->get($this->url)->assertHeader('X-Content-Type-Options', 'nosniff');
});

it('supports HEAD metadata requests without requiring an account', function (): void {
    $this->head($this->url)->assertOk()->assertHeader('Content-Type', $this->mime);
});

it('returns the document even when the browser Accept header prefers JSON', function (): void {
    $this->getJson($this->url)->assertOk()->assertDownload($this->filename)->assertHeader('Content-Type', $this->mime);
});

it('does not let a file query parameter choose a different repository file', function (): void {
    $response = $this->get($this->url.'?file=README.md')->assertOk();
    expect($response->baseResponse->getFile()->getRealPath())->toBe(realpath($this->path));
});

it('ignores traversal attempts in path query values', function (): void {
    $response = $this->get($this->url.'?path=..%2F..%2FREADME.md')->assertOk();
    expect($response->baseResponse->getFile()->getRealPath())->toBe(realpath($this->path));
});

it('does not allow an alternate filename query to rewrite the attachment identity', function (): void {
    $this->get($this->url.'?filename=other.html')->assertOk()->assertDownload($this->filename);
});

it('does not invent a PDF when an unsupported format is requested in a query', function (): void {
    $this->get($this->url.'?format=pdf')->assertOk()->assertHeader('Content-Type', $this->mime);
});

it('does not expose arbitrary files through trailing route segments', function (): void {
    $this->get($this->url.'/README.md')->assertNotFound();
});

it('rejects POST instead of treating the download as a creation action', function (): void {
    $this->post($this->url)->assertStatus(405);
});

it('rejects PUT instead of accepting template modifications', function (): void {
    $this->put($this->url)->assertStatus(405);
});

it('rejects DELETE instead of deleting the repository artifact', function (): void {
    $this->delete($this->url)->assertStatus(405);
});

it('starts no imports predictions or other background work during download', function (): void {
    $this->get($this->url)->assertOk();
    Bus::assertNothingDispatched();
    Http::assertNothingSent();
});

it('publishes the public Commish download metadata alongside existing tools', function (): void {
    $this->mock(NhlTeamLines::class)->shouldReceive('read')->once()->andReturn([]);
    $this->get(route('tools.lines'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Tools/Lines')
        ->where('shell.tools.0.label', 'Schedule')
        ->where('shell.tools.1.label', 'Lines')
        ->where('shell.tools.2.label', 'Constitution Template')
        ->where('shell.tools.2.group', 'Commish')
        ->where('shell.tools.2.href', $this->url)
        ->where('shell.tools.2.download', $this->filename));
});
