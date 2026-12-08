#!/usr/bin/env node
import { chromium } from 'playwright';

// Fixed read-only method: never accept arbitrary browser RPC bodies or mutations.
const args = process.argv.slice(2);
const option = name => args[args.indexOf(name) + 1] ?? '';
const league = option('--league-id');
const period = option('--period');
const date = option('--date');
const matchup = option('--matchup');
const profile = option('--profile');
let context;
try {
    if (!args.includes('--league-id') || !/^[a-zA-Z0-9]+$/.test(league)
        || !args.includes('--period') || !/^[1-9][0-9]*$/.test(period)
        || !args.includes('--date') || !/^\d{4}-\d{2}-\d{2}$/.test(date)
        || !args.includes('--matchup') || !/^[a-zA-Z0-9]+_[a-zA-Z0-9]+$/.test(matchup)
        || !args.includes('--profile') || !profile) throw new Error('Invalid matchup selection.');
    context = await chromium.launchPersistentContext(profile, { headless: args.includes('--headless') });
    const response = await context.request.post(`https://www.fantrax.com/fxpa/req?leagueId=${encodeURIComponent(league)}`, {
        timeout: 20000, headers: { accept: 'application/json', 'content-type': 'application/json' },
        data: { msgs: [{ method: 'getLiveScoringStats', data: {
            leagueId: league, period, date, matchupId: matchup,
            viewType: '2', playerViewType: '2', sppId: '-1', newView: 'True',
        } }] },
    });
    if (!response.ok()) throw new Error('Matchup read failed.');
    const payload = await response.json();
    process.stdout.write(JSON.stringify(payload));
} catch {
    process.stdout.write(JSON.stringify({ pageError: { code: 'MATCHUP_BROWSER_UNAVAILABLE' } }));
    process.exitCode = 1;
} finally {
    if (context) await context.close();
}
