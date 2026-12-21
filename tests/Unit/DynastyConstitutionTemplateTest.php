<?php

declare(strict_types=1);

beforeEach(function (): void {
    $directory = dirname(__DIR__, 2).'/docs/commissioner/';
    $this->source = file_get_contents($directory.'dynasty-league-constitution-template.md');
    $this->package = file_get_contents($directory.'dynasty-league-constitution-template.docx');

    // The static artifact stores its XML uncompressed, so these read-only checks
    // need neither ext-zip nor a new document-library dependency.
    preg_match('~<w:document\b.*?</w:document>~s', $this->package, $match);
    expect($match)->toHaveKey(0);
    $this->document = new \DOMDocument();
    expect($this->document->loadXML($match[0]))->toBeTrue();
    $this->xpath = new \DOMXPath($this->document);
    $this->xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
    $this->wordText = implode("\n", array_map(
        fn (\DOMNode $node): string => $node->textContent,
        iterator_to_array($this->xpath->query('//w:body//w:t')),
    ));
    $this->section = function (string $heading): string {
        preg_match('~^## '.preg_quote($heading, '~').'\R(.*?)(?=^## |\z)~ms', $this->source, $match);

        return $match[1] ?? '';
    };
    $this->table = function (string $section, string $heading): array {
        $lines = explode("\n", ($this->section)($section));
        $rows = [];
        $reading = false;
        foreach ($lines as $line) {
            if (str_starts_with($line, '| '.$heading.' |')) {
                $reading = true;
                continue;
            }
            if (! $reading) {
                continue;
            }
            if (! str_starts_with($line, '|')) {
                break;
            }
            $cells = array_map('trim', explode('|', trim($line, '| ')));
            if ($cells[0] !== '---') {
                $rows[$cells[0]] = array_slice($cells, 1);
            }
        }

        return $rows;
    };
});

it('ships a static editable Word document without macros or external document loading', function (): void {
    expect(substr($this->package, 0, 4))->toBe("PK\x03\x04");
    expect($this->package)->toContain('word/document.xml', 'word/styles.xml', 'word/footer1.xml');
    expect($this->package)->not->toContain('vbaProject', '<w:documentProtection');
    preg_match_all('~<Relationships\b.*?</Relationships>~s', $this->package, $relationships);
    expect($relationships[0])->not->toBeEmpty();
    foreach ($relationships[0] as $xml) {
        $document = new \DOMDocument();
        expect($document->loadXML($xml))->toBeTrue();
        $xpath = new \DOMXPath($document);
        $xpath->registerNamespace('r', 'http://schemas.openxmlformats.org/package/2006/relationships');
        foreach ($xpath->query('//r:Relationship[@TargetMode="External"]') as $relationship) {
            expect($relationship->getAttribute('Type'))->toBe('http://schemas.openxmlformats.org/officeDocument/2006/relationships/hyperlink');
            expect($relationship->getAttribute('Target'))->toBe('https://dynastyiq.com');
        }
    }
});

it('keeps every source heading paragraph and table cell in the downloadable Word copy', function (): void {
    foreach (explode("\n", $this->source) as $line) {
        $line = trim($line);
        if ($line === '' || preg_match('/^\|[\s|:-]+\|$/', $line)) {
            continue;
        }
        $values = str_starts_with($line, '|')
            ? array_map('trim', explode('|', trim($line, '| ')))
            : [preg_replace('/^#{1,3} /', '', $line)];
        foreach ($values as $value) {
            expect($this->wordText)->toContain($value);
        }
    }
});

it('provides fourteen navigable numbered rule sections in Word', function (): void {
    $headings = $this->xpath->query('//w:body/w:p[w:pPr/w:pStyle[@w:val="Heading1"]]');
    $numbers = [];
    foreach ($headings as $heading) {
        if (preg_match('/^(\d+)\./', $heading->textContent, $match)) {
            $numbers[] = (int) $match[1];
        }
    }
    expect($numbers)->toBe(range(1, 14));
});

it('explains the defaults and requires removing one scoring and pickup alternative', function (): void {
    $guide = ($this->section)('Commissioner’s guide — remove before publishing');
    expect($guide)->toContain('starting constitution', 'default')->not->toBe('');
    expect($guide)->toContain('head-to-head points OR head-to-head categories', 'FAAB blind bidding OR first-come, first-served pickups');
    expect($guide)->toContain('Delete the unused option', 'Supporting defaults to review', '24-team league');
});

it('places prospects and contract rules after rosters and before transactions', function (): void {
    $rosters = strpos($this->source, '## 4. Rosters');
    $prospects = strpos($this->source, '## 5. Prospects');
    $contracts = strpos($this->source, '## 6. NHL contracts');
    $transactions = strpos($this->source, '## 7. Free agents');
    expect($rosters < $prospects && $prospects < $contracts && $contracts < $transactions)->toBeTrue();
});

it('allocates twenty starting positions and three bench places without exceeding twenty three', function (): void {
    $table = ($this->table)('4. Rosters and daily lineups', 'Position');
    $actual = array_map(fn (array $row): int => (int) $row[0], $table);
    expect($actual)->toBe(['Center (C)' => 4, 'Left wing (LW)' => 4, 'Right wing (RW)' => 4, 'Defense (D)' => 6, 'Goalie (G)' => 2, 'Bench' => 3]);
    expect(array_sum($actual))->toBe(23);
    expect(array_sum($actual) - $actual['Bench'])->toBe(20);
});

it('keeps daily game time locks and excludes bench statistics', function (): void {
    $section = ($this->section)('4. Rosters and daily lineups');
    expect($section)->toContain('change their lineups daily', 'locks at the scheduled start', 'Bench players earn no points');
});

it('provides twenty minor slots without introducing a second competition', function (): void {
    $section = ($this->section)('5. Prospects and minor-league roster');
    expect($section)->toContain('20 minor-league roster slots', 'no separately scored minor-league competition');
});

it('defines strict prospect thresholds using NHL regular season games only', function (): void {
    $table = ($this->table)('5. Prospects and minor-league roster', 'Player type');
    expect($table)->toBe(['Skater' => ['Fewer than 100 career NHL regular-season games'], 'Goalie' => ['Fewer than 50 career NHL regular-season games']]);
    expect(($this->section)('5. Prospects and minor-league roster'))->toContain('NHL playoff games do not count', 'At 100 games for a skater or 50 for a goalie');
});

it('uses NHL cap hits and terms and updates the ceiling and floor every season', function (): void {
    $section = ($this->section)('6. NHL contracts, salary cap and injured reserve');
    expect($section)->toContain('actual NHL average annual cap hits', 'Contract lengths follow the actual NHL contract', 'match the NHL’s official salary cap and floor for that season');
});

it('grants seven IR places with cap relief and immediate healthy activation', function (): void {
    $section = ($this->section)('6. NHL contracts, salary cap and injured reserve');
    expect($section)->toContain('seven IR slots', 'IR salaries do not count', 'activated immediately', 'no discretionary grace period');
    expect($section)->not->toContain('seven days', 'one week');
});

it('preserves all agreed PGHL skater point values and additive bonuses', function (): void {
    $table = ($this->table)('3. Scoring and regular-season matchups — choose one scoring option', 'Skater statistic');
    expect(array_map(fn (array $row): float => (float) $row[0], $table))->toBe([
        'Goal' => 4.0, 'Assist' => 3.0, 'Game-winning goal' => 1.0, 'Power-play point' => 1.0,
        'Shorthanded point' => 1.5, 'Hat trick' => 1.0, 'Shot on goal' => 0.25, 'Hit' => 0.4, 'Blocked shot' => 0.5,
    ]);
    expect(($this->section)('3. Scoring and regular-season matchups — choose one scoring option'))->toContain('Bonuses are additive');
});

it('preserves goalie point deductions and prevents counting both position tables', function (): void {
    $table = ($this->table)('3. Scoring and regular-season matchups — choose one scoring option', 'Goalie statistic');
    expect(array_map(fn (array $row): float => (float) $row[0], $table))->toBe([
        'Win' => 5.0, 'Goal against' => -1.1, 'Save' => 0.25, 'Shutout' => 3.0, 'Overtime loss' => 1.0, 'Goal' => 10.0, 'Assist' => 5.0,
    ]);
    expect(($this->section)('3. Scoring and regular-season matchups — choose one scoring option'))->toContain('not both position tables');
});

it('contains ten equal categories with lower GAA and pooled goalie ratios', function (): void {
    $table = ($this->table)('3. Scoring and regular-season matchups — choose one scoring option', 'Category');
    expect(array_keys($table))->toBe(['Goals', 'Assists', 'Power-play points', 'Shots on goal', 'Hits', 'Blocked shots', 'Goalie wins', 'Saves', 'Save percentage', 'Goals-against average']);
    expect($table['Goals-against average'])->toBe(['Lower']);
    expect(($this->section)('3. Scoring and regular-season matchups — choose one scoring option'))->toContain('pooled totals');
});

it('retains two distinct pickup systems and four weekly adds with no offseason cap', function (): void {
    $section = ($this->section)('7. Free agents and pickups — choose one acquisition option');
    expect($section)->toContain('Option A — FAAB blind bidding', 'Option B — First-come, first-served pickups', 'maximum of four', 'Offseason additions are unlimited');
    expect($section)->toContain('receives $100', '$1 minimum', 'no FAAB budget');
});

it('keeps the agreed playoff size length reseeding and two week buffer', function (): void {
    $section = ($this->section)('9. Standings, playoffs and tiebreakers');
    expect($section)->toContain('top eight teams', 'three one-week rounds', 'Reseed after every round', 'two full weeks before');
    expect($section)->toContain('1 vs 8, 2 vs 7, 3 vs 6 and 4 vs 5');
});

it('retains private trade concerns and payment before future pick transfers', function (): void {
    $section = ($this->section)('8. Trading, salary retention and buyouts');
    expect($section)->toContain('contact the commissioner privately', 'Sunday after the NHL trade deadline', 'Before trading away any draft pick from a future season', 'must pay the entry fee for that season');
    expect($section)->not->toContain('17 votes', 'veto vote');
});

it('provides three retention slots separate from three buyout slots with fifty percent limits', function (): void {
    $section = ($this->section)('8. Trading, salary retention and buyouts');
    expect($section)->toContain('three salary-retention slots', 'three buyout slots', 'up to 50%', '50% of the remaining contract value', 'separate limits');
});

it('keeps the buyout example arithmetically consistent without charging another teams retention twice', function (): void {
    $section = ($this->section)('8. Trading, salary retention and buyouts');
    preg_match('/\$([\d,]+) annual cap hit and (three) contract years/', $section, $salary);
    preg_match('/annual charge is \$([\d,]+)/', $section, $charge);
    expect((int) str_replace(',', '', $salary[1]) * 3 / 2)->toEqual((int) str_replace(',', '', $charge[1]) * 3);
    expect($section)->toContain('do not charge another team’s retained portion a second time');
});

it('fills the startup rosters using a randomized snake and a paused four hour clock', function (): void {
    $section = ($this->section)('10. Drafts and draft lottery');
    expect($section)->toContain('Randomize the order', 'snake draft', '43 rounds', '23 main-roster and 20 minor-league', 'four hours', 'midnight to 10 a.m. Eastern', 'does not reset');
    expect(23 + 20)->toBe(43);
});

it('limits the annual draft to three linear rounds from the current NHL draft class', function (): void {
    $section = ($this->section)('10. Drafts and draft lottery');
    expect($section)->toContain('three rounds', 'only players selected in that year’s NHL draft', 'linear order in every round');
});

it('preserves eight Super Duper lottery weights that total one hundred percent', function (): void {
    $table = ($this->table)('10. Drafts and draft lottery', 'Group and consolation finish');
    $weights = array_map(fn (array $row): int => (int) $row[0], array_values($table));
    expect($weights)->toBe([27, 22, 17, 12, 7, 6, 5, 4]);
    expect(array_sum($weights))->toBe(100);
});

it('documents the sixteen team lottery adaptation without duplicate winning teams or unresolved pick slots', function (): void {
    $section = ($this->section)('10. Drafts and draft lottery');
    expect($section)->toContain('13–16', '9–12', 'removed from the second draw', 'normalize those remaining weights to 100%', 'cannot win both draws');
    expect($section)->toContain('assign picks 3–8 to the six remaining teams', 'picks 9–16', 'Rounds two and three use reverse regular-season standings');
});

it('separates the twenty five dollar fee pool from platform fees and future prepayments', function (): void {
    $section = ($this->section)('11. Fees, prize pool and payouts');
    expect($section)->toContain('$25 USD per team', 'Platform fees are collected separately', 'Future-season money must not be counted', '16 × $25 = $400');
    expect(16 * 25)->toBe(400);
});

it('allocates the whole prize pool using the approved sixty twenty five fifteen split', function (): void {
    $table = ($this->table)('11. Fees, prize pool and payouts', 'Award');
    unset($table['Total']);
    $percentages = array_map(fn (array $row): int => (int) $row[0], $table);
    $amounts = array_map(fn (array $row): int => (int) substr($row[1], 1), $table);
    expect($percentages)->toBe(['Champion' => 60, 'Runner-up' => 25, 'Regular-season winner' => 15]);
    expect(array_sum($percentages))->toBe(100);
    foreach ($percentages as $award => $percentage) {
        expect($amounts[$award])->toEqual(400 * $percentage / 100);
    }
    expect(array_sum($amounts))->toBe(400);
});

it('requires eleven affirmative votes at sixteen teams and preserves the agreed removal discretion', function (): void {
    expect(($this->section)('13. Rule changes, expansion and adoption'))->toContain('two-thirds of all franchises, rounded up', '11 affirmative votes', 'during the offseason');
    expect((int) ceil(16 * 2 / 3))->toBe(11);
    $conduct = ($this->section)('12. Manager conduct, vacancies and disputes');
    expect($conduct)->toContain('reserves the right to remove managers for abuse or deliberate tanking');
    expect($conduct)->not->toContain('three warnings', 'three strikes');
});

it('places the supplied branded title and league name before the commissioner guide', function (): void {
    $cover = substr($this->wordText, 0, strpos($this->wordText, 'Commissioner’s guide — remove before publishing'));
    expect($cover)->toContain('dynastyiq.com', 'DYNASTY HOCKEY LEAGUE', 'Constitution', '[League name]', 'LEAGUE DETAILS');
    expect($cover)->not->toContain('An editable starting document');
});

it('retains all editable league details on the supplied cover', function (): void {
    $cover = substr($this->wordText, 0, strpos($this->wordText, 'Commissioner’s guide — remove before publishing'));
    foreach (['[Season]', '[Name and contact]', '[Platform and league link]', '[Channel or contact method]', '[Name or service]', '[Adoption date]'] as $field) {
        expect($cover)->toContain($field);
    }
    expect($cover)->toContain('EFFECTIVE DATE', 'VERSION', '1.0');
});

it('embeds the cover logo inside the document instead of fetching a remote image', function (): void {
    $this->xpath->registerNamespace('a', 'http://schemas.openxmlformats.org/drawingml/2006/main');
    $this->xpath->registerNamespace('r', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships');
    expect($this->xpath->query('//w:drawing//a:blip[@r:embed="rIdCoverImage"]')->length)->toBe(1);
    expect($this->xpath->query('//w:drawing//a:blip[@r:link]')->length)->toBe(0);
    expect($this->package)->toContain('word/media/constitution-cover.png', 'image/png');
});

it('isolates the supplied cover layout from the unchanged body page margins', function (): void {
    $cover = $this->xpath->query('//w:body/w:p/w:pPr/w:sectPr/w:pgMar')->item(0);
    $body = $this->xpath->query('//w:body/w:sectPr/w:pgMar')->item(0);
    $namespace = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    expect($cover)->not->toBeNull();
    expect($body)->not->toBeNull();
    expect($cover->getAttributeNS($namespace, 'top'))->toBe('800');
    expect($body->getAttributeNS($namespace, 'top'))->toBe('1080');
    expect($this->xpath->query('//w:sectPr')->length)->toBe(2);
});

it('starts the guide on a new page after the supplied cover', function (): void {
    $paragraphs = $this->xpath->query('//w:body/w:p');
    $guide = null;
    $guideIndex = null;
    $coverEndIndex = null;
    foreach ($paragraphs as $index => $paragraph) {
        if ($this->xpath->query('w:pPr/w:sectPr', $paragraph)->length > 0) {
            $coverEndIndex = $index;
        }
        if ($paragraph->textContent === 'Commissioner’s guide — remove before publishing') {
            $guide = $paragraph;
            $guideIndex = $index;
        }
    }
    expect($guide)->not->toBeNull();
    expect($guideIndex)->toBe($coverEndIndex + 1);
    expect($this->xpath->query('w:pPr/w:pageBreakBefore', $guide)->length)->toBe(1);
});
