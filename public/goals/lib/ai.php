<?php
// "Have AI create my icon": Claude draws an original emblem for a hero as SVG.
// The API key lives in goals-data/anthropic_key.txt (written by the deploy from
// a GitHub secret), never in the repo. The Claude library is installed into
// lib/vendor by the deploy.

const GT_AI_MODEL = 'claude-opus-5-5';
const GT_AI_PER_USER_DAY = 12;   // icons one person can make per day
const GT_AI_ALL_DAY = 150;       // icons the whole app can make per day

function gt_ai_key() {
    $k = getenv('ANTHROPIC_API_KEY') ?: '';
    $f = gt_data_dir() . '/anthropic_key.txt';
    if ($k === '' && is_readable($f)) $k = trim((string)file_get_contents($f));
    return $k;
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

function gt_ai_icon($uid, array $h) {
    // Local testing only: a canned drawing instead of calling Claude.
    if (getenv('GT_AI_FAKE') && in_array(PHP_SAPI, ['cli-server', 'cli'], true)) return gt_svg_clean((string)file_get_contents(getenv('GT_AI_FAKE')));
    if (!gt_ai_ready()) gt_fail('AI icons are not switched on yet.', 503);
    $since = time() - 86400;
    if ((int)gt_val('SELECT COUNT(*) FROM ai_uses WHERE user_id = ? AND at > ?', [$uid, $since]) >= GT_AI_PER_USER_DAY)
        gt_fail('That is plenty of AI icons for today. Try again tomorrow.', 429);
    if ((int)gt_val('SELECT COUNT(*) FROM ai_uses WHERE at > ?', [$since]) >= GT_AI_ALL_DAY)
        gt_fail('The AI artist is resting for today. Try again tomorrow.', 429);
    gt_exec('INSERT INTO ai_uses (user_id, at) VALUES (?, ?)', [$uid, time()]);

    require_once __DIR__ . '/vendor/autoload.php';
    @set_time_limit(150);
    $client = new \Anthropic\Client(apiKey: gt_ai_key(), requestOptions: ['timeout' => 120.0, 'maxRetries' => 1]);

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
