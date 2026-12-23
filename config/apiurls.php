<?php

declare(strict_types=1);

return [


    /*
    |--------------------------------------------------------------------------
    | Patreon API Configuration
    |--------------------------------------------------------------------------
    */
    'patreon' => [
        'base' => env('PATREON_BASE_URL', 'https://www.patreon.com/api/oauth2/v2'),

        'client_id'     => env('PATREON_CLIENT_ID'),
        'client_secret'=> env('PATREON_CLIENT_SECRET'),

        'auth' => [
            'in' => 'none',
        ],

        'endpoints' => [
            // OAuth
            'authorize' => '/oauth2/authorize',
            'token'     => 'https://www.patreon.com/api/oauth2/token',

            // API v2
            'identity'          => '/identity',
            'campaigns'         => '/campaigns',
            'campaign'          => '/campaigns/{campaignId}',
            'campaign_tiers'    => '/campaigns/{campaignId}/tiers',
            'campaign_members'  => '/campaigns/{campaignId}/members',
        ],
    ],

    
    /*
    |--------------------------------------------------------------------------
    | NHL API Configuration
    |--------------------------------------------------------------------------
    |
    | The NHL API does not require an API key; all endpoints use simple GET
    | requests. We mark auth.in = 'none' so our HTTP client knows not to
    | inject any credentials.
    |
    */
    'nhl_content' => [
        'base' => 'https://forge-dapi.d3.nhle.com/v2/content/en-us',
    ],
    'nhl' => [
        'base'      => env('NHL_BASE_URL', 'https://api-web.nhle.com/v1'),
        'auth'      => [
            'in'   => 'none',
        ],
        'endpoints' => [
            'player_landing' => '/player/{playerId}/landing',
            'roster_current' => '/roster/{teamAbbrev}/current',
            'roster_season'  => '/roster/{teamAbbrev}/{seasonId}',
            'prospects'      => '/prospects/{teamAbbrev}',
            'draft_picks'    => '/draft/picks/{year}/all',
            'standings_now'  => '/standings/now',
            'pbp'            => '/gamecenter/{gameId}/play-by-play',
            'boxscore'       => '/gamecenter/{gameId}/boxscore',
            'right_rail'     => '/gamecenter/{gameId}/right-rail',
            'dailyscores'    => '/score/{date}',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Highlightly NHL & NCAAH API Configuration
    |--------------------------------------------------------------------------
    |
    | Credentials and timeouts live in services.highlightly. Use
    | HighlightlyNhlClient to retain quota headers and select platform headers.
    |
    */
    'highlightly' => [
        'base' => env('HIGHLIGHTLY_BASE_URL', 'https://nhl.highlightly.net'),
        'endpoints' => [
            'bookmakers' => '/bookmakers',
            'bookmaker' => '/bookmakers/{id}',
            'head_to_head' => '/head-2-head',
            'highlights' => '/highlights',
            'highlight_geo_restrictions' => '/highlights/geo-restrictions/{id}',
            'highlight' => '/highlights/{id}',
            'last_five_games' => '/last-five-games',
            'matches' => '/matches',
            'match' => '/matches/{id}',
            'odds' => '/odds',
            'standings' => '/standings',
            'teams' => '/teams',
            'team_statistics' => '/teams/statistics/{id}',
            'team' => '/teams/{id}',
            'lineups' => '/lineups/{matchId}',
            'players' => '/players',
            'player' => '/players/{id}',
            'player_statistics' => '/players/{id}/statistics',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | NHL Stats API Configuration
    |--------------------------------------------------------------------------
    |
    | The NHL stats API is a separate namespace from the web API above.
    |
    */
    'nhl_stats' => [
        'base'      => env('NHL_STATS_BASE_URL', 'https://api.nhle.com/stats/rest/en'),
        'auth'      => [
            'in'   => 'none',
        ],
        'endpoints' => [
            'teams' => '/team',
            'team'  => '/team/id/{teamId}',
            'players' => '/players',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | The Odds API Configuration
    |--------------------------------------------------------------------------
    |
    | The Odds API v4 requires an API key sent as the apiKey query parameter.
    | DynastyIQ should use NHL as the identity authority and treat these
    | endpoints as betting-market source payloads.
    |
    */
    'the_odds_api' => [
        'base' => env('THE_ODDS_API_BASE_URL', 'https://api.the-odds-api.com'),
        'key' => env('THE_ODDS_API_KEY'),
        'nhl_sport_key' => env('THE_ODDS_API_NHL_SPORT_KEY', 'icehockey_nhl'),
        'auth' => [
            'in' => 'query',
            'name' => 'apiKey',
        ],
        'endpoints' => [
            'sports' => '/v4/sports',
            'events' => '/v4/sports/{sportKey}/events',
            'odds' => '/v4/sports/{sportKey}/odds',
            'scores' => '/v4/sports/{sportKey}/scores',
            'event_markets' => '/v4/sports/{sportKey}/events/{eventId}/markets',
            'event_odds' => '/v4/sports/{sportKey}/events/{eventId}/odds',
            'historical_odds' => '/v4/historical/sports/{sportKey}/odds',
            'historical_events' => '/v4/historical/sports/{sportKey}/events',
            'historical_event_odds' => '/v4/historical/sports/{sportKey}/events/{eventId}/odds',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | odds-api.net Configuration
    |--------------------------------------------------------------------------
    |
    | odds-api.net requires an API key sent in the X-API-Key header. DynastyIQ
    | should use these endpoints as betting-market source payloads and keep NHL
    | API data as the hockey identity and statistics authority.
    |
    */
    'odds_api_net' => [
        'base' => env('ODDS_API_NET_BASE_URL', 'https://api.odds-api.net/v1'),
        'key' => env('ODDS_API_NET_KEY'),
        'nhl_sport_key' => env('ODDS_API_NET_NHL_SPORT_KEY', 'icehockey'),
        'nhl_league_key' => env('ODDS_API_NET_NHL_LEAGUE_KEY', 'nhl'),
        'auth' => [
            'in' => 'header',
            'name' => 'X-API-Key',
            'type' => null,
        ],
        'endpoints' => [
            'sports' => '/sports',
            'leagues' => '/leagues',
            'bookmakers' => '/bookmakers',
            'coverage' => '/coverage',
            'events' => '/events',
            'event_snapshot' => '/events/{eventId}/odds/snapshot',
            'event_stream' => '/events/{eventId}/odds/stream',
            'event_websocket' => '/events/{eventId}/odds/ws',
            'event_history' => '/events/{eventId}/odds/history',
            'event_history_stream' => '/events/{eventId}/odds/history/stream',
            'event_history_websocket' => '/events/{eventId}/odds/history/ws',
            'event_results' => '/events/{eventId}/results',
            'usage' => '/usage',
            'status' => '/status',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Fantrax API Configuration
    |--------------------------------------------------------------------------
    |
    | Fantrax requires a developer API key on every external API request.
    | The calling server's outbound IP must also be approved by Fantrax.
    |
    */
    'fantrax' => [
        'base'      => env('FANTRAX_BASE_URL', 'https://www.fantrax.com/fxea'),
        'key'       => env('FANTRAX_API_KEY'),
        'user_agent' => 'DynastyIQ/1.0',
        'browser_profile_path' => env('FANTRAX_BROWSER_PROFILE_PATH'),
        'browser_headless' => env('FANTRAX_BROWSER_HEADLESS', false),
        'node_path' => env('FANTRAX_NODE_PATH'),
        'auth'      => [
            'in'   => 'query',
            'name' => 'apiKey',
        ],
        'endpoints' => [
            'players'           => '/general/getPlayerIds?sport=NHL',
            'adp'               => '/general/getAdp',
            'player_data'       => '/general/getPlayerProfile?leagueId={leagueId}&playerId={playerId}',
            'user_leagues'      => '/general/getLeagues?userSecretId={userSecretId}',
            'league_info'       => '/general/getLeagueInfo?leagueId={leagueId}',
            'matchup_scores'    => '/general/getMatchupScores?leagueId={leagueId}',
            'draft_picks'       => '/general/getDraftPicks?leagueId={leagueId}',
            'draft_results'     => '/general/getDraftResults?leagueId={leagueId}',
            'team_rosters'      => '/general/getTeamRosters?leagueId={leagueId}',
            'standings'         => '/general/getStandings?leagueId={leagueId}',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | CapWages API Configuration
    |--------------------------------------------------------------------------
    |
    | CapWages requires an API key sent as a Bearer token in the
    | Authorization header.
    |
    */
    'capwages' => [
        'base'      => env('CAPWAGES_BASE_URL', 'https://capwages.com/api/gateway/v1'),
        'key'       => env('CAPWAGES_API_KEY'),
        'auth'      => [
            'in'   => 'header',
            'name' => 'Authorization',
            'type' => 'ApiKey',
        ],
        'endpoints' => [
            'players'       => '/players',
            'player_detail' => '/players/{slug}',
            'lineups'       => '/lineups/{teamSlug}',
        ],
        'team_slugs' => [
            'ANA' => 'anaheim-ducks',
            'BOS' => 'boston-bruins',
            'BUF' => 'buffalo-sabres',
            'CAR' => 'carolina-hurricanes',
            'CBJ' => 'columbus-blue-jackets',
            'CGY' => 'calgary-flames',
            'CHI' => 'chicago-blackhawks',
            'COL' => 'colorado-avalanche',
            'DAL' => 'dallas-stars',
            'DET' => 'detroit-red-wings',
            'EDM' => 'edmonton-oilers',
            'FLA' => 'florida-panthers',
            'LAK' => 'los-angeles-kings',
            'MIN' => 'minnesota-wild',
            'MTL' => 'montreal-canadiens',
            'NJD' => 'new-jersey-devils',
            'NSH' => 'nashville-predators',
            'NYI' => 'new-york-islanders',
            'NYR' => 'new-york-rangers',
            'OTT' => 'ottawa-senators',
            'PHI' => 'philadelphia-flyers',
            'PIT' => 'pittsburgh-penguins',
            'SEA' => 'seattle-kraken',
            'SJS' => 'san-jose-sharks',
            'STL' => 'st-louis-blues',
            'TBL' => 'tampa-bay-lightning',
            'TOR' => 'toronto-maple-leafs',
            'UTA' => 'utah-mammoth',
            'VAN' => 'vancouver-canucks',
            'VGK' => 'vegas-golden-knights',
            'WPG' => 'winnipeg-jets',
            'WSH' => 'washington-capitals',
        ],
    ],


    /*
    |--------------------------------------------------------------------------
    | Discord API Configuration
    |--------------------------------------------------------------------------
    |
    | Discord requires an API key sent as a Bearer token in the
    | Authorization header.
    |
    */
    'discord-bot' => [
        'base'      => env('DISCORD_BASE_URL', 'https://discord.com/api/v10'),
        'key'       => env('DISCORD_BOT_TOKEN'),
        'auth'      => [
            'in'   => 'header',
            'name' => 'Authorization',
            'type' => 'Bot',
        ],
        'endpoints' => [
            'guild_members'       => '/guilds/{guildId}/members',
            'guild_member'       => '/guilds/{guildId}/members/{discordUserId}',
        ],
    ],

];
