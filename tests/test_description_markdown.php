<?php
/**
 * Standalone test for ctwpsync_description_to_html() (no WordPress needed).
 *
 * Run: php tests/test_description_markdown.php
 */

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../includes/DescriptionFormatter.php';

$failures = 0;
function check(string $name, string $markdown, array $mustContain, array $mustNotContain = []): void {
	global $failures;
	$html = ctwpsync_description_to_html($markdown);
	$problems = [];
	foreach ($mustContain as $needle) {
		if (!str_contains($html, $needle)) {
			$problems[] = "missing: $needle";
		}
	}
	foreach ($mustNotContain as $needle) {
		if (str_contains($html, $needle)) {
			$problems[] = "unexpected: $needle";
		}
	}
	if ($problems) {
		$failures++;
		echo "FAIL $name\n  " . implode("\n  ", $problems) . "\n  --- output ---\n$html\n";
	} else {
		echo "ok   $name\n";
	}
}

// The formats offered by the ChurchTools description editor
check('heading 1-3', "# Eins\n\n## Zwei\n\n### Drei", ['<h1>Eins</h1>', '<h2>Zwei</h2>', '<h3>Drei</h3>']);
check('bullet list', "- Brot\n- Wein", ['<ul>', '<li>Brot</li>', '<li>Wein</li>']);
check('bullet list (*)', "* Brot\n* Wein", ['<ul>', '<li>Brot</li>']);
check('numbered list', "1. Begrüssung\n2. Budget", ['<ol>', '<li>Begrüssung</li>', '<li>Budget</li>']);
check('quote', "> Der Herr ist mein Hirte", ['<blockquote>', 'Der Herr ist mein Hirte']);
check('code block', "```\n<b>x</b> **y**\n```", ['<pre><code>', '&lt;b&gt;x&lt;/b&gt; **y**']);
check('bold / italic', "**fett** und *kursiv* und _kursiv2_", ['<strong>fett</strong>', '<em>kursiv</em>', '<em>kursiv2</em>']);
check('markdown link', "[Budget](https://example.org/b.pdf)", ['<a href="https://example.org/b.pdf">Budget</a>']);

// Real description exactly as delivered by the ChurchTools API (reporting site, 2026-11-30)
$real = "**Einladung zur ordentlichen Kirchgemeindeversammlung**\n\nMontag, 30.11.2026, 19.00 Uhr\n\n<br />\n\n**Traktanden**\\\n1\nBegrüssung durch Co-Präsidium\n\n2\n&#x20;Budget 2027 (s. Link) / Finanzplan 2027-2031\n\nNidau, Oktober 2026\nKirchgemeinderat Nidau";
check('real description', $real, [
	'<strong>Einladung zur ordentlichen Kirchgemeindeversammlung</strong>',
	"<strong>Traktanden</strong><br />\n1 Begrüssung", // line break after the title, number + text on one line
	"<p>2 &#x20;Budget 2027",
	'<p>&nbsp;</p>',                                    // the editor's empty line
	"Nidau, Oktober 2026 Kirchgemeinderat Nidau",
], ['**', '\\', "1<br", '<p><br']);

// Behaviour that must not change for existing plain-text / HTML descriptions
check('soft break is no line break', "Zeile 1\nZeile 2\n\nAbsatz 2", ["Zeile 1 Zeile 2", "</p>\n<p>Absatz 2</p>"], ['<br']);
check('code block keeps its lines', "```\nZeile 1\nZeile 2\n```", ["Zeile 1\nZeile 2"]);
check('list keeps its lines', "- Brot\n- Wein\n\nText", ["<ul>\n<li>Brot</li>\n<li>Wein</li>\n</ul>\n<p>Text</p>"]);
check('hard break two spaces', "Zeile 1  \nZeile 2", ["Zeile 1<br />\nZeile 2"]);
check('hard break backslash', "Zeile 1\\\nZeile 2", ["Zeile 1<br />\nZeile 2"], ['\\']);
check('raw html kept', 'Text <strong>fett</strong> <a href="https://example.org">Link</a>', ['<strong>fett</strong>', '<a href="https://example.org">Link</a>']);
check('hashtag is no heading', "#Gottesdienst am Sonntag", ['#Gottesdienst'], ['<h1>']);
check('date is no list glitch', "24.12.2026 Heiligabend", ['24.12.2026 Heiligabend'], ['<ol>']);
check('empty', "   ", [], ['<p>']);

// Plugin markers must survive so the later replacements still work
check('link marker', "Mehr: #LINK:Anmeldung:#", ['#LINK:Anmeldung:#']);
check('link marker at line start', "#LINK:Anmeldung:#\n\nText", ['#LINK:Anmeldung:#'], ['<h1>']);
check('escaped flyer marker', "\\#FLYER:Flyer\\_2026:\\#", ['#FLYER:Flyer_2026:#'], ['\\']);

echo $failures === 0 ? "\nAll tests passed\n" : "\n$failures test(s) FAILED\n";
exit($failures === 0 ? 0 : 1);
