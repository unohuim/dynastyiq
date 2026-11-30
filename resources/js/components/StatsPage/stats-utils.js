const HYDRATED_ROW_FALLBACK_KEYS = new Set([
    'gp',
    'fantasy_pts_pg',
    'fantasy_pts_per_game',
]);

/** Describe actual rate bars; goalie GAA is inverted so longer always means better. */
export function statsDashboardMetricBar(row, key, maximums = {}) {
    if (!['sv_pct', 'gaa', 'pts_pg'].includes(key)) return null;
    const raw = statValueForKey(row, key);
    if (raw === null || raw === undefined || raw === '' || !Number.isFinite(Number(raw))) return null;
    const value = Number(raw);
    const maximum = Number(maximums[key]);
    const fraction = key === 'sv_pct' ? (value > 1 ? value / 100 : value)
        : key === 'gaa' ? (maximum > 0 ? 1 - value / maximum : 1)
            : (maximum > 0 ? value / maximum : 0);
    const width = Math.max(0, Math.min(1, fraction)) * 100;
    return {
        width,
        display: key === 'sv_pct' ? (value > 1 ? value / 100 : value).toFixed(3) : value.toFixed(2),
        color: key !== 'gaa' ? 'stats-rate-sky' : width >= 66.67 ? 'stats-rate-green' : width >= 33.33 ? 'stats-rate-yellow' : 'stats-rate-orange',
        description: key === 'sv_pct' ? 'Save percentage out of 100%.'
            : key === 'gaa' ? 'Lower GAA fills more of the bar, relative to the highest GAA in this report.'
                : 'Points per game relative to the highest rate in this report.',
    };
}

const hasMeaningfulStatValue = (value) => value !== undefined
    && value !== null
    && value !== ''
    && value !== 0
    && value !== '0';

const statValueAliases = (key) => {
    const normalized = String(key ?? '').toLowerCase();

    if (normalized === 'gp') return ['gp', 'games_played', 'gamesPlayed', 'games'];

    return [key];
};

const firstStatValueForKeys = (source, keys, meaningfulOnly = false) => {
    if (!source || typeof source !== 'object') return undefined;

    return keys.map((key) => source?.[key]).find((value) => {
        if (meaningfulOnly) return hasMeaningfulStatValue(value);

        return value !== undefined && value !== null && value !== '';
    });
};

export function statValueForKey(row, key) {
    const normalized = String(key ?? '').toLowerCase();
    const keys = statValueAliases(key);
    const nestedValue = firstStatValueForKeys(row?.stats, keys);
    const rowValue = firstStatValueForKeys(row, keys);

    if (HYDRATED_ROW_FALLBACK_KEYS.has(normalized)) {
        return firstStatValueForKeys(row, keys, true)
            ?? firstStatValueForKeys(row?.stats, keys, true)
            ?? rowValue
            ?? nestedValue;
    }

    return nestedValue ?? rowValue;
}

const avatarObserver = typeof window !== 'undefined' && 'IntersectionObserver' in window
    ? new IntersectionObserver((entries, observer) => {
        entries.forEach((entry) => {
            if (!entry.isIntersecting) return;

            const img = entry.target;
            const src = img.dataset.avatarSrc;

            if (src) {
                img.src = src;
                delete img.dataset.avatarSrc;
            }

            observer.unobserve(img);
        });
    }, { rootMargin: '400px 0px' })
    : null;

export function deferAvatarImageSrc(img, avatarUrl) {
    const src = String(avatarUrl ?? '').trim();

    if (!src) return;

    if (!avatarObserver) {
        img.src = src;
        return;
    }

    img.dataset.avatarSrc = src;
    avatarObserver.observe(img);
}

const leagueRosterPlatform = (settings = {}) => ['fantrax', 'yahoo'].includes(String(settings?.leaguePlatform ?? ''));

export function leagueRosterHeadings(headings, settings = {}) {
    if (settings?.ownerColumn !== true || !leagueRosterPlatform(settings)) {
        return headings;
    }

    const source = Array.isArray(headings) ? headings : [];
    const seen = new Set();

    return [...source, { key: 'gp', label: 'GP' }].filter((heading) => {
        const key = String(heading?.key ?? '');
        if (key === '' || seen.has(key)) return false;

        seen.add(key);
        return true;
    });
}

export function sortData(data, sortKey, sortDirection = 'desc') {
    if (!sortKey) return data;

    return [...data].sort((a, b) => {
        const key = sortKey === 'toi' ? 'toi_seconds' : sortKey;
        const aValue = statValueForKey(a, key);
        const bValue = statValueForKey(b, key);

        if (aValue < bValue) return sortDirection === 'asc' ? -1 : 1;
        if (aValue > bValue) return sortDirection === 'asc' ? 1 : -1;
        return 0;
    });
}

const PROSPECT_POSITION_ORDER = ['C', 'L', 'R', 'D', 'G'];

const prospectPositionRank = (label) => {
    const index = PROSPECT_POSITION_ORDER.indexOf(label);

    return index === -1 ? PROSPECT_POSITION_ORDER.length : index;
};

const positionTokens = (value) => String(value ?? '')
    .toUpperCase()
    .split(/[^A-Z]+/)
    .filter(Boolean);

export function isLeagueProspectMode(settings = {}) {
    return ['skaters', 'goalies'].includes(String(settings?.leagueProspectMode ?? ''));
}

export function prospectPositionGroup(row = {}) {
    const tokens = [
        ...positionTokens(row?.pos),
        ...positionTokens(row?.position),
        ...positionTokens(row?.eligible_positions),
        ...positionTokens(row?.position_eligibility),
        ...positionTokens(row?.fantrax_position),
        ...positionTokens(row?.roster_slot),
        ...positionTokens(row?.pos_type),
        ...positionTokens(row?.type),
    ];

    if (tokens.some((token) => token === 'C')) return 'C';
    if (tokens.some((token) => ['LW', 'L'].includes(token))) return 'L';
    if (tokens.some((token) => ['RW', 'R'].includes(token))) return 'R';
    if (tokens.some((token) => token === 'D')) return 'D';
    if (tokens.some((token) => token === 'G')) return 'G';
    if (tokens.some((token) => token === 'F')) return 'F';

    return 'Other';
}

export function groupRowsByProspectPosition(rows = []) {
    const groups = new Map();

    rows.forEach((row) => {
        const label = prospectPositionGroup(row);

        if (!groups.has(label)) {
            groups.set(label, []);
        }

        groups.get(label).push(row);
    });

    return [...groups.entries()]
        .sort(([a], [b]) => {
            const rank = prospectPositionRank(a) - prospectPositionRank(b);

            return rank !== 0 ? rank : String(a).localeCompare(String(b));
        })
        .map(([label, groupedRows]) => ({ label, rows: groupedRows }));
}

export function formatContractValue(value) {
    return value ?? 0;
}


export const statFormatters = {
    contract_value: val => formatContractValue(val),
    league: val => formatLeagueName(val),
    shooting_percentage: val => typeof val === 'number' ? (val * 100).toFixed(1) + '%' : val,
    ipp: val => formatPercentageTwoDecimals(val),
    gsax: val => formatGoalsAboveExpected(val),
    gax: val => formatGoalsAboveExpected(val),
    avgPTSpGP: val => typeof val === 'number' ? Number(val).toFixed(2) : val,
    g_per_gp: val => formatOneDecimalTruncated(val),
    pts_per_gp: val => formatOneDecimalTruncated(val),
};

export function formatStatValue(key, val) {
    const formatter = statFormatters[key];
    return formatter ? formatter(val) : val ?? '';
}

function formatOneDecimalTruncated(value) {
    const number = typeof value === 'number' ? value : Number(value);

    if (!Number.isFinite(number)) {
        return value ?? '';
    }

    return (Math.trunc(number * 10) / 10).toFixed(1);
}

function formatGoalsAboveExpected(value) {
    if (value === null || value === undefined || value === '') return '—';
    const number = Number(value);
    return Number.isFinite(number) ? `${number > 0 ? '+' : ''}${number.toFixed(2)}` : '—';
}

function formatPercentageTwoDecimals(value) {
    if (value === null || value === undefined || value === '') return '—';

    const number = typeof value === 'number' ? value : Number(value);

    if (!Number.isFinite(number)) {
        return value ?? '';
    }

    return `${(number * 100).toFixed(2)}%`;
}

function formatLeagueName(value) {
    return String(value ?? '').slice(0, 8);
}


const teamGradients = {
    ANA: 'linear-gradient(to bottom, #FF6F00, #000000)',
    ARI: 'linear-gradient(to bottom, #8C2633, #000000)',
    BOS: 'linear-gradient(to bottom, #FFB81C, #000000)',
    BUF: 'linear-gradient(to bottom, #002654, #FDBB2F)',
    CGY: 'linear-gradient(to bottom, #C8102E, #F1BE48)',
    CAR: 'linear-gradient(to bottom, #CC0000, #000000)',
    CHI: 'linear-gradient(to bottom, #CF0A2C, #000000)',
    COL: 'linear-gradient(to bottom, #6F263D, #236192)',
    CBJ: 'linear-gradient(to bottom, #002654, #A6A6A6)',
    DAL: 'linear-gradient(to bottom, #006847, #000000)',
    DET: 'linear-gradient(to bottom, #CE1126, #FFFFFF)',
    EDM: 'linear-gradient(to bottom, #FF4C00, #041E42)',
    FLA: 'linear-gradient(to bottom, #041E42, #C8102E)',
    LAK: 'linear-gradient(to bottom, #A2AAAD, #000000)',
    MIN: 'linear-gradient(to bottom, #154734, #A6192E)',
    MTL: 'linear-gradient(to bottom, #AF1E2D, #192168)',
    NSH: 'linear-gradient(to bottom, #FFB81C, #041E42)',
    NJD: 'linear-gradient(to bottom, #CE1126, #000000)',
    NYI: 'linear-gradient(to bottom, #00539B, #F47D30)',
    NYR: 'linear-gradient(to bottom, #0038A8, #CE1126)',
    OTT: 'linear-gradient(to bottom, #E31837, #000000)',
    PHI: 'linear-gradient(to bottom, #FA4616, #000000)',
    PIT: 'linear-gradient(to bottom, #FFB81C, #000000)',
    SEA: 'linear-gradient(to bottom, #001628, #99D9D9)',
    SJS: 'linear-gradient(to bottom, #006D75, #000000)',
    STL: 'linear-gradient(to bottom, #002F87, #FDB827)',
    TBL: 'linear-gradient(to bottom, #002868, #00529B)',
    TOR: 'linear-gradient(to bottom, #00205B, #003E7E)',
    VAN: 'linear-gradient(to bottom, #00205B, #00843D)',
    VGK: 'linear-gradient(to bottom, #B4975A, #333F48)',
    WSH: 'linear-gradient(to bottom, #C8102E, #041E42)',
    WPG: 'linear-gradient(to bottom, #041E42, #7B303D)',
};

export function teamBg(teamAbbrev) {
    return teamGradients[teamAbbrev] || 'linear-gradient(to bottom, #e5e7eb, #9ca3af)';
}

/** Official NHL logo for a known NHL abbreviation; other leagues retain text badges. */
export function teamLogoUrl(teamAbbrev) {
    const team = String(teamAbbrev ?? '').trim().toUpperCase();

    return Object.hasOwn(teamGradients, team) || team === 'UTA'
        ? `https://assets.nhle.com/logos/nhl/svg/${team}_light.svg` : null;
}

/** Shared legacy report rate calculations, reused without mounting the legacy page runtime. */
export function locallySlicedStatsRows(rows, headings, slice = 'total', canSlice = true) {
    if (!canSlice || slice === 'total') return rows;

    const keys = new Set((Array.isArray(headings) ? headings : [])
      .map((heading) => String(heading?.key ?? ''))
      .filter((key) => key !== '' && shouldSliceStatKey(key)));

    return (Array.isArray(rows) ? rows : []).map((row) => {
      const totals = row?.__slice_totals && typeof row.__slice_totals === 'object' ? row.__slice_totals : {};
      const gamesPlayed = Number(totals.gp ?? row?.gp ?? 0);
      const toiSeconds = Number(totals.toi_total_seconds ?? row?.toi_total_seconds ?? (Number(row?.toi_seconds ?? 0) * gamesPlayed));
      const next = {
        ...row,
        stats: row?.stats && typeof row.stats === 'object' ? { ...row.stats } : undefined,
      };

      keys.forEach((key) => {
        const total = Number(totals[key] ?? statValueForKey(row, key));
        if (!Number.isFinite(total)) return;

        if (slice === 'pgp') {
          next[key] = gamesPlayed > 0 ? Math.round((total / gamesPlayed) * 100) / 100 : 0;
        } else if (slice === 'p60') {
          next[key] = toiSeconds > 0 ? Math.round((total / (toiSeconds / 3600)) * 100) / 100 : 0;
        }

        if (next.stats) {
          next.stats[key] = next[key];
        }
      });

      return next;
    });
}


export function shouldSliceStatKey(key) {
    const normalized = String(key).toLowerCase();
    if (
      normalized.endsWith('_pg')
      || normalized.endsWith('_p60')
      || normalized.endsWith('_per_gp')
      || normalized.endsWith('_per_60')
      || normalized.endsWith('_percentage')
      || normalized.endsWith('_pct')
      || normalized.endsWith('_p')
      || normalized === 'gaa'
      || normalized === 'sv_pct'
      || normalized === 'shooting_percentage'
    ) {
      return false;
    }

    return !new Set([
      '__rk',
      '__owner',
      'age',
      'team',
      'league',
      'pos',
      'position',
      'pos_type',
      'type',
      'player',
      'name',
      'gp',
      'toi',
      'toi_seconds',
      'toi_total_seconds',
      'contract',
      'contract_value',
      'contract_value_num',
      'contract_last_year',
      'contract_last_year_num',
      'contract_term',
      'contract_length',
      'contract_type',
      'drafted_overall_pick',
      'drafted_year',
      'drafted_label',
    ]).has(normalized);
}
