<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\CommunityNotificationDelivery;
use App\Models\DiscordServer;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** One bounded delivery request, with existing public-webhook endpoint validation. */
class CommunityNotificationTransport
{
    /** Share DNS pinning and native Discord recognition without invoking prediction publication. */
    public function __construct(private readonly PredictionWebhookDelivery $endpoints)
    {
    }

    /** @return array{status:int,message_id:string|null} Confirm remote acceptance; never log URL tokens. */
    public function send(CommunityNotificationDelivery $delivery, array $report): array
    {
        $config = $delivery->configuration;
        $bot = $config['delivery_method'] === 'bot';
        $url = $delivery->destination;
        $discord = $bot || $this->endpoints->isDiscordDestination($url);
        $options = ['allow_redirects' => false, 'proxy' => ''];
        $headers = ['X-DIQ-Event' => 'community.report', 'X-DIQ-Delivery-Id' => $delivery->request_id];
        if ($bot) {
            $server = DiscordServer::where('organization_id', $delivery->organization_id)->find($config['discord_server_id']);
            $token = (string) config('apiurls.discord-bot.key');
            if (! $server || $token === '' || ! preg_match('/^\d{6,25}$/', (string) $config['channel_id'])) {
                throw new RuntimeException('The DIQ bot destination is no longer available. Update its server and channel.');
            }
            app(DiqBotManagement::class)->assertAllowed($server->discord_guild_id, 'reports');
            $channelUrl = 'https://discord.com/api/v10/channels/'.$config['channel_id'];
            $check = Http::withToken($token, 'Bot')->withOptions($options)->connectTimeout(3)->timeout(8)->get($channelUrl);
            if (! $check->successful() || (string) $check->json('guild_id') !== (string) $server->discord_guild_id) {
                throw new RuntimeException('The DIQ bot cannot access this channel in the configured server.');
            }
            $url = $channelUrl.'/messages';
            $headers['Authorization'] = 'Bot '.$token;
        } else {
            [$host, $address] = $this->endpoints->publicDestination($url);
            $pinned = str_contains($address, ':') ? '['.$address.']' : $address;
            $options['curl'] = [CURLOPT_RESOLVE => [$host.':443:'.$pinned]];
            if ($discord) {
                $parts = parse_url($url);
                parse_str($parts['query'] ?? '', $query);
                $url = 'https://'.$host.$parts['path'].'?'.http_build_query([...$query, 'wait' => 'true']);
            }
        }
        $body = $discord ? $this->discordBody($report) : ['event' => 'community.report', 'id' => $delivery->request_id, 'data' => $report];
        $response = Http::withHeaders($headers)->withOptions($options)->connectTimeout(5)->timeout(15)->post($url, $body);
        if (! $response->successful()) {
            throw new RuntimeException('Notification destination rejected the message (HTTP '.$response->status().').');
        }
        $message = $discord ? $response->json('id') : null;
        if ($discord && (! is_string($message) || $message === '')) {
            throw new RuntimeException('Discord did not confirm a message ID. Check the channel before sending again.');
        }

        if ($bot) {
            app(DiqBotManagement::class)->observe(['event_id' => 'report:'.$delivery->request_id,
                'guild_id' => $server->discord_guild_id, 'channel_id' => $config['channel_id'], 'kind' => 'report',
                'direction' => 'system', 'status' => 'succeeded', 'content' => 'Report delivered: '.$report['title'], 'source' => 'community_report']);
        }

        return ['status' => $response->status(), 'message_id' => $message];
    }

    /** @return array<string,mixed> Compact readable leader report; mention parsing is always disabled. */
    public function discordBody(array $report): array
    {
        $lines = collect($report['rows'])->take(10)->map(fn (array $row, int $index): string =>
            ($index + 1).'. **'.mb_substr(str_replace(['*', '`'], '', $row['name']), 0, 120).'** — '.mb_substr((string) $row['detail'], 0, 180));
        $description = $report['report']."\n".$report['period']."\n\n".($lines->isEmpty() ? 'No matching results in this period.' : $lines->join("\n"));

        return ['allowed_mentions' => ['parse' => []], 'embeds' => [[
            'title' => mb_substr($report['title'], 0, 256), 'description' => mb_substr($description, 0, 3900),
            'color' => 5793266, 'timestamp' => $report['generated_at'],
            'footer' => ['text' => mb_substr('DynastyIQ · '.$report['timezone'].' · '.$report['note'], 0, 500)],
        ]]];
    }
}
