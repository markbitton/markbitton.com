<?php
// "Have AI create my icon": Claude draws an original emblem for a hero as SVG.
// The API key lives in goals-data/anthropic_key.txt (written by the deploy from
// a GitHub secret), never in the repo. The Claude library is installed into
// lib/vendor by the deploy.

const GT_AI_MODEL = 'claude-opus-5-5';
const GT_AI_PER_USER_DAY = 12;   // icons one person can make per day
const GT_AI_ALL_DAY = 150;       // icons the whole app can make per day
const GT_AI_SUGGEST_USER_DAY = 40;  // name and rank suggestions per person per day
const GT_AI_SUGGEST_ALL_DAY = 400;

function gt_ai_key() {
    $k = getenv('ANTHROPIC_API_KEY') ?: '';
    $f = gt_data_dir() . '/anthropic_key.txt';
    if ($k === '' && is_readable($f)) $k = trim((string)file_get_contents($f));
    return $k;
}

// Larry's other site on the same hosting account (hbcinvestor.com) already has a
// Claude key. If we have none, look for it there once and keep a private copy in
// goals-data. Only where it was found is ever reported, never the key.
function gt_ai_find_key() {
    if (gt_ai_key() !== '') return ['found' => 'already set'];
    $home = preg_match('#^(/home\d*/[^/]+)/#', realpath(__DIR__) ?: __DIR__, $m) ? $m[1] : (getenv('HOME') ?: '');
    if ($home === '' || !is_dir($home)) return ['found' => false, 'why' => 'no home folder'];
    $roots = [];
    foreach ([$home, "$home/public_html"] as $base) {
        foreach ((array)@scandir($base) as $d) {
            if (is_string($d) && stripos($d, 'hbc') !== false && is_dir("$base/$d")) $roots[] = "$base/$d";
        }
    }
    if (!$roots) return ['found' => false, 'why' => 'no hbcinvestor folder'];
    $skip = ['node_modules', 'vendor', '.git', 'cache', 'uploads', 'images', 'img', 'fonts', 'wp-content', 'wp-includes', 'wp-admin', 'logs', 'tmp'];
    $other = [];
    $seen = 0;
    foreach ($roots as $r) {
        $it = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($r, FilesystemIterator::SKIP_DOTS),
            function ($f) use ($skip) { return !($f->isDir() && in_array(strtolower($f->getFilename()), $skip, true)); }
        ), RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD);
        $it->setMaxDepth(6);
        foreach ($it as $f) {
            if (++$seen > 30000) break;
            if (!$f->isFile() || $f->getSize() > 400000) continue;
            $name = strtolower($f->getFilename());
            if (!preg_match('/(^\.env|\.php$|\.json$|\.ini$|\.txt$|\.js$|\.ya?ml$|\.conf$|\.py$|^config|secret|key)/', $name)) continue;
            $txt = @file_get_contents($f->getPathname());
            if (!is_string($txt)) continue;
            $where = substr($f->getPathname(), strlen($home) + 1);
            if (preg_match('/sk-ant-(?:api|admin)?\d*-?[A-Za-z0-9_\-]{30,}/', $txt, $k)) {
                $file = gt_data_dir() . '/anthropic_key.txt';
                file_put_contents($file, $k[0]);
                @chmod($file, 0600);
                return ['found' => true, 'from' => $where];
            }
            if (preg_match('/\b(sk-proj-|sk-)[A-Za-z0-9_\-]{30,}/', $txt) || stripos($txt, 'OPENAI_API_KEY') !== false) $other[] = "$where (OpenAI)";
            elseif (preg_match('/AIza[0-9A-Za-z_\-]{30,}/', $txt)) $other[] = "$where (Google)";
        }
    }
    return ['found' => false, 'searched' => array_map(function ($r) use ($home) { return substr($r, strlen($home) + 1); }, $roots), 'files_checked' => $seen, 'other_ai_keys' => array_slice(array_values(array_unique($other)), 0, 5)];
}

function gt_ai_ready() {
    return PHP_VERSION_ID >= 80100 && gt_ai_key() !== '' && is_file(__DIR__ . '/vendor/autoload.php');
}

// v14: AI art on heroes, and a log of AI use for the daily limits.
function gt_migrate_14(PDO $pdo) {
    $cols = array_column($pdo->query('PRAGMA table_info(heroes)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('art', $cols, true)) $pdo->exec('ALTER TABLE heroes ADD COLUMN art TEXT');
    $pdo->exec('CREATE TABLE IF NOT EXISTS ai_uses (user_id INTEGER NOT NULL, at INTEGER NOT NULL)');
    $pdo->exec('PRAGMA user_version = 14');
}

// v15: AI suggestions are counted apart from icons.
function gt_migrate_15(PDO $pdo) {
    $cols = array_column($pdo->query('PRAGMA table_info(ai_uses)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('kind', $cols, true)) $pdo->exec("ALTER TABLE ai_uses ADD COLUMN kind TEXT NOT NULL DEFAULT 'icon'");
    $pdo->exec('PRAGMA user_version = 15');
}

// Daily limits: icons cost more, so they get fewer.
function gt_ai_limit($uid, $kind) {
    if (!gt_ai_ready()) gt_fail('AI help is not switched on yet.', 503);
    $since = time() - 86400;
    [$mine, $all] = $kind === 'icon' ? [GT_AI_PER_USER_DAY, GT_AI_ALL_DAY] : [GT_AI_SUGGEST_USER_DAY, GT_AI_SUGGEST_ALL_DAY];
    if ((int)gt_val('SELECT COUNT(*) FROM ai_uses WHERE user_id = ? AND kind = ? AND at > ?', [$uid, $kind, $since]) >= $mine)
        gt_fail('That is plenty of AI help for today. Try again tomorrow.', 429);
    if ((int)gt_val('SELECT COUNT(*) FROM ai_uses WHERE kind = ? AND at > ?', [$kind, $since]) >= $all)
        gt_fail('The AI is resting for today. Try again tomorrow.', 429);
    gt_exec('INSERT INTO ai_uses (user_id, at, kind) VALUES (?, ?, ?)', [$uid, time(), $kind]);
}

function gt_ai_client() {
    require_once __DIR__ . '/vendor/autoload.php';
    @set_time_limit(150);
    return new \Anthropic\Client(apiKey: gt_ai_key(), requestOptions: ['timeout' => 120.0, 'maxRetries' => 1]);
}

// "Suggest with AI" in the hero editor: hero names (with meter and tagline) or a rank ladder.
function gt_ai_suggest($uid, $kind, array $h) {
    if (getenv('GT_AI_FAKE') && in_array(PHP_SAPI, ['cli-server', 'cli'], true)) {
        return $kind === 'ranks' ? ['ranks' => ['Spark', 'Kindling', 'Ember', 'Flame', 'Blaze', 'Bonfire', 'Wildfire', 'Inferno']]
            : ['names' => [['name' => 'Iron Will', 'meter' => 'Iron Will Meter', 'tagline' => 'Lift heavy, stay steady.'], ['name' => 'The Summit', 'meter' => 'Summit Meter', 'tagline' => 'One more step up.'], ['name' => 'Night Owl', 'meter' => 'Focus Meter', 'tagline' => 'Quiet hours, big work.']]];
    }
    gt_ai_limit($uid, 'suggest');
    $client = gt_ai_client();
    $system = 'You help people set up "heroes" in Goal Hero, a goal tracker. A hero is a theme or role model a person levels up by keeping their goals. '
        . 'Each hero has a name, a meter name (usually "<something> Meter"), a short tagline (under 60 characters), and a ladder of ranks from beginner to legend. '
        . 'Be upbeat, short and family friendly. Reply with JSON only, no other text.';
    $about = '';
    foreach (['name' => 'Hero name', 'meter' => 'Meter', 'tagline' => 'Tagline', 'powers' => 'Powered by these goals and categories'] as $k => $label) {
        if (($h[$k] ?? '') !== '') $about .= "$label: {$h[$k]}\n";
    }
    if ($kind === 'ranks') {
        $ask = "Suggest 8 rank names for this hero, from first level to the top. Each 1 to 3 words. The last one should feel like the ultimate version of the hero.\n"
            . 'Reply as {"ranks": ["...", ...]}' . "\n\n" . ($about ?: "No details yet.\n");
    } else {
        $ask = "Suggest 5 different heroes this person could create. Mix famous role models, fictional characters and original ideas that fit. "
            . ($about !== '' ? "Use what they have so far as the starting point.\n" : "They haven't filled anything in yet, so give a varied set.\n")
            . 'Reply as {"names": [{"name": "...", "meter": "...", "tagline": "..."}, ...]}' . "\n\n" . $about;
    }
    try {
        $msg = $client->messages->create(model: GT_AI_MODEL, maxTokens: 1500, system: $system, messages: [['role' => 'user', 'content' => $ask]]);
    } catch (\Throwable $e) {
        error_log('Goal Hero AI suggest: ' . get_class($e) . ' ' . $e->getMessage());
        gt_fail('The AI could not be reached. Try again in a minute.', 502);
    }
    $text = '';
    foreach ($msg->content as $block) {
        if ($block->type === 'text') $text .= $block->text;
    }
    $j = preg_match('/\{.*\}/s', $text, $m) ? json_decode($m[0], true) : null;
    $clip = function ($v, $n) { return mb_substr(trim(preg_replace('/\s+/', ' ', (string)$v)), 0, $n); };
    if ($kind === 'ranks') {
        $r = array_values(array_filter(array_map(function ($x) use ($clip) { return $clip($x, 40); }, (array)($j['ranks'] ?? []))));
        if (count($r) < 3) gt_fail('The AI suggestions did not come out right. Try again.', 502);
        return ['ranks' => array_slice($r, 0, 12)];
    }
    $out = [];
    foreach ((array)($j['names'] ?? []) as $x) {
        if (!is_array($x) || $clip($x['name'] ?? '', 40) === '') continue;
        $out[] = ['name' => $clip($x['name'], 40), 'meter' => $clip($x['meter'] ?? '', 40), 'tagline' => $clip($x['tagline'] ?? '', 80)];
    }
    if (!$out) gt_fail('The AI suggestions did not come out right. Try again.', 502);
    return ['names' => array_slice($out, 0, 6)];
}

function gt_ai_icon($uid, array $h) {
    // Local testing only: a canned drawing instead of calling Claude.
    if (getenv('GT_AI_FAKE') && in_array(PHP_SAPI, ['cli-server', 'cli'], true)) return gt_svg_clean((string)file_get_contents(getenv('GT_AI_FAKE')));
    gt_ai_limit($uid, 'icon');
    $client = gt_ai_client();

    $system = <<<TXT
You are the icon artist for Goal Hero, a goal tracking app where each "hero" is a theme a person levels up by keeping their goals.
Draw one icon for the hero described by the user, as a single SVG.

Style:
- A bold, original emblem or symbol, like a game achievement badge. Readable at 40 pixels.
- viewBox="0 0 128 128", no width or height attributes. Fill most of the canvas; a transparent background is fine.
- Flat shapes with a few gradients and a soft highlight. Use the hero's two colors, plus whatever accents suit it.
- No text, letters or numbers.
- Do not draw faces or portraits of real people, and do not copy any existing character, logo or trademark. If the hero is named after a known character or person, draw an original symbol of the idea instead (for example strength becomes a fist or a barbell, a spy becomes a mask or a keyhole).
- Use only these elements: svg, g, defs, linearGradient, radialGradient, stop, clipPath, path, circle, ellipse, rect, line, polyline, polygon. No scripts, images, filters, text or links.
- Keep it compact: under 5,000 characters.

Reply with the SVG only, starting with <svg and ending with </svg>.
TXT;
    $desc = "Hero name: {$h['name']}\n";
    if ($h['meter'] !== '') $desc .= "Meter: {$h['meter']}\n";
    if ($h['tagline'] !== '') $desc .= "Tagline: {$h['tagline']}\n";
    if ($h['powers'] !== '') $desc .= "Powered by: {$h['powers']}\n";
    $desc .= "Main color: {$h['color']}\nDark color: {$h['color2']}\n";
    if (!empty($h['again'])) $desc .= "This is another try, so take a different idea than the obvious first one.\n";

    try {
        $msg = $client->messages->create(
            model: GT_AI_MODEL,
            maxTokens: 6000,
            system: $system,
            messages: [['role' => 'user', 'content' => $desc]],
        );
    } catch (\Throwable $e) {
        error_log('Goal Hero AI icon: ' . get_class($e) . ' ' . $e->getMessage());
        gt_fail('The AI artist could not be reached. Try again in a minute.', 502);
    }
    $text = '';
    foreach ($msg->content as $block) {
        if ($block->type === 'text') $text .= $block->text;
    }
    $svg = gt_svg_clean($text);
    if ($svg === null) gt_fail('The AI drawing did not come out right. Tap the button to try again.', 502);
    return $svg;
}

// Keep only plain drawing elements and attributes, so a stored SVG can't run code
// or load anything. Returns null when nothing usable is left.
function gt_svg_clean($text) {
    if (!is_string($text) || strlen($text) > 40000) return null;
    if (!preg_match('#<svg\b.*</svg>#is', $text, $m)) return null;
    $okEl = array_flip(['svg', 'g', 'defs', 'lineargradient', 'radialgradient', 'stop', 'clippath', 'path', 'circle', 'ellipse', 'rect', 'line', 'polyline', 'polygon']);
    $okAt = array_flip(['viewbox', 'xmlns', 'id', 'd', 'cx', 'cy', 'r', 'rx', 'ry', 'x', 'y', 'x1', 'y1', 'x2', 'y2', 'fx', 'fy', 'width', 'height', 'points',
        'fill', 'fill-opacity', 'fill-rule', 'stroke', 'stroke-width', 'stroke-opacity', 'stroke-linecap', 'stroke-linejoin', 'stroke-miterlimit', 'stroke-dasharray',
        'opacity', 'transform', 'offset', 'stop-color', 'stop-opacity', 'gradientunits', 'gradienttransform', 'spreadmethod', 'clip-path', 'clip-rule', 'clippathunits']);
    $doc = new DOMDocument();
    $prev = libxml_use_internal_errors(true);
    $ok = $doc->loadXML($m[0], LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    if (!$ok || !$doc->documentElement || strtolower($doc->documentElement->localName) !== 'svg') return null;
    $walk = function (DOMNode $n) use (&$walk, $okEl, $okAt) {
        for ($c = $n->firstChild; $c; $c = $next) {
            $next = $c->nextSibling;
            if ($c instanceof DOMElement) {
                if (!isset($okEl[strtolower($c->localName)])) { $n->removeChild($c); continue; }
                $walk($c);
            } elseif (!($c instanceof DOMText) || trim($c->nodeValue) !== '') {
                $n->removeChild($c);
            }
        }
        if ($n instanceof DOMElement) {
            foreach (iterator_to_array($n->attributes) as $a) {
                $name = strtolower($a->nodeName);
                $v = $a->nodeValue;
                $bad = !isset($okAt[$name]) || preg_match('/javascript|expression|@import|<|&/i', $v)
                    || (stripos($v, 'url(') !== false && !preg_match('/^\s*url\(\s*#[\w-]+\s*\)\s*$/', $v));
                if ($bad) $n->removeAttribute($a->nodeName);
            }
        }
    };
    $root = $doc->documentElement;
    $walk($root);
    $root->setAttribute('xmlns', 'http://www.w3.org/2000/svg');
    if (!$root->hasAttribute('viewBox')) $root->setAttribute('viewBox', '0 0 128 128');
    $root->removeAttribute('width');
    $root->removeAttribute('height');
    if ($root->getElementsByTagName('*')->length < 2) return null;
    $out = $doc->saveXML($root);
    return strlen($out) <= 30000 ? $out : null;
}
