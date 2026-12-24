<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;
use RuntimeException;

/** Last-mile policy for existing Laravel Discord bot writes, including older announcement paths. */
class DiqBotHttpPolicy
{
    /** Derive guild scope only from fixed Discord API resources; never inspect unrelated requests. */
    public function check(RequestInterface $request): RequestInterface
    {
        if (! in_array($request->getUri()->getHost(), ['discord.com', 'discordapp.com'], true)
            || ! str_starts_with($request->getHeaderLine('Authorization'), 'Bot ')
            || in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            return $request;
        }
        $management = app(DiqBotManagement::class);
        if (! $management->available()) {
            return $request;
        }
        $path = $request->getUri()->getPath();
        // Explicit administrative removal must also work on a paused connection.
        if ($request->getMethod() === 'DELETE' && preg_match('~/users/@me/guilds/\d+$~', $path)) {
            return $request;
        }
        $guild = null;
        if (preg_match('~/guilds/(\d+)~', $path, $matches)) {
            $guild = $matches[1];
        } elseif (preg_match('~/channels/(\d+)~', $path, $matches)) {
            $response = Http::withHeaders(['Authorization' => $request->getHeaderLine('Authorization')])
                ->withOptions(['allow_redirects' => false, 'proxy' => ''])->connectTimeout(2)->timeout(4)
                ->get('https://discord.com/api/v10/channels/'.$matches[1]);
            if (! $response->successful()) {
                throw new RuntimeException('DIQ could not verify this destination before sending.');
            }
            $guild = $response->json('guild_id');
        }
        $management->assertAllowed($guild, 'connection');
        if (preg_match('~/guilds/\d+/(?:roles|members/\d+/roles)(?:/|$)~', $path)) {
            $management->assertAllowed($guild, 'roles');
        }
        if ($request->getHeaderLine('X-DIQ-Bot-Feature') === 'drafts') {
            $management->assertAllowed($guild, 'drafts');
        }

        return $request->withoutHeader('X-DIQ-Bot-Feature');
    }
}
