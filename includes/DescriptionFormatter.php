<?php
/**
 * Converts the ChurchTools appointment description to HTML.
 *
 * ChurchTools stores the description ("Beschreibung") as Markdown: its editor
 * offers headings 1-3, bullet and numbered lists, quotes and code blocks plus
 * inline bold/italic/links. Events Manager renders post_content as HTML, so
 * without this step the Markdown shows up literally ("**Traktanden**").
 *
 * This file has no WordPress dependency (the caller sanitises the result with
 * wp_kses_post()), so it can be exercised by the standalone scripts in tests/.
 */

if (!function_exists('ctwpsync_description_to_html')) {
	/**
	 * Convert a ChurchTools description (Markdown) to HTML.
	 *
	 * - Line breaks follow Markdown, exactly as ChurchTools displays the text: a
	 *   plain newline inside a paragraph is only a space ("1", newline, "Begrüssung" is
	 *   shown as "1 Begrüssung"); a real line break is a backslash at the end of the line
	 *   (what the ChurchTools editor writes for Shift+Enter) or two trailing spaces.
	 * - A paragraph consisting only of "<br />" is the editor's empty line.
	 * - Raw HTML in older descriptions passes through unchanged. The result is
	 *   NOT sanitised: always run it through wp_kses_post() before saving.
	 * - The plugin's own "#LINK:text:#" / "#FLYER:text:#" markers survive verbatim
	 *   so the later replacement steps still find them.
	 *
	 * @param string|null $text Description as delivered by the ChurchTools API
	 * @return string HTML (unsanitised), or the input unchanged if no Markdown parser is available
	 */
	function ctwpsync_description_to_html(?string $text): string {
		$text = str_replace(["\r\n", "\r"], "\n", (string) $text);
		if (trim($text) === '') {
			return '';
		}
		if (!class_exists('Parsedown')) {
			// vendor/ missing or incomplete: keep the previous behaviour
			return $text;
		}

		// Take the plugin markers out before parsing: the Markdown serialiser may
		// have escaped their "#" ("\#LINK:...:\#"), and a marker at the start of a
		// line must never be read as a heading. The token is purely alphanumeric,
		// so the parser leaves it alone.
		$markers = [];
		$text = preg_replace_callback(
			'/\\\\?#(LINK|FLYER):(.*?):\\\\?#/',
			function (array $m) use (&$markers): string {
				$token = 'CTWPSYNCMARKER' . count($markers) . 'X';
				// Undo Markdown backslash escapes inside the marker title
				$title = preg_replace('/\\\\([^a-zA-Z0-9\s])/u', '$1', $m[2]);
				$markers[$token] = '#' . $m[1] . ':' . $title . ':#';
				return $token;
			},
			$text
		) ?? $text;

		// CommonMark hard line break ("\" at the end of a line), which Parsedown
		// does not know: rewrite it to the two-trailing-spaces form it does.
		$text = preg_replace('/(?<!\\\\)\\\\\n/', "  \n", $text) ?? $text;

		// The editor writes an empty line as a paragraph containing only "<br />".
		// Left as raw HTML it ends up as a stray "</p>" after WordPress' wpautop().
		$text = preg_replace('/^[ \t]*<br\s*\/?>[ \t]*$/mi', '&nbsp;', $text) ?? $text;

		$parser = new Parsedown();
		if (method_exists($parser, 'setStrictMode')) {
			// "#Text" without a space is not a heading (e.g. hashtags)
			$parser->setStrictMode(true);
		}
		$html = trim($parser->text($text));

		// WordPress (wpautop, applied when the event is displayed) turns every newline
		// left inside a paragraph into a <br />. Markdown soft breaks must stay a
		// space, so join those lines here; newlines next to block tags and after a
		// real <br /> are kept, and <pre> blocks are left untouched.
		$blockTag = '</?(?:p|ul|ol|li|h[1-6]|blockquote|pre|hr|br|table|thead|tbody|tr|td|th|div)\b[^>]*>';
		$parts = preg_split('#(<pre\b.*?</pre>)#si', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
		if (is_array($parts)) {
			foreach ($parts as $i => $part) {
				if ($i % 2 === 1) {
					continue; // <pre>...</pre>
				}
				$part = preg_replace('#(' . $blockTag . ')\n#i', "$1\x01", $part) ?? $part;
				$part = preg_replace('#\n(?=' . $blockTag . ')#i', "\x01", $part) ?? $part;
				$parts[$i] = str_replace(["\n", "\x01"], [' ', "\n"], $part);
			}
			$html = implode('', $parts);
		}

		if ($markers) {
			$html = strtr($html, $markers);
		}
		return $html;
	}
}
