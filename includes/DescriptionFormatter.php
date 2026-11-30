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
	 * - Single line breaks stay line breaks (as before, and as ChurchTools shows them).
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

		// CommonMark hard line break ("\" at the end of a line): every newline
		// becomes a <br> below anyway, so just drop the backslash.
		$text = preg_replace('/(?<!\\\\)\\\\\n/', "\n", $text) ?? $text;

		$parser = new Parsedown();
		$parser->setBreaksEnabled(true);
		if (method_exists($parser, 'setStrictMode')) {
			// "#Text" without a space is not a heading (e.g. hashtags)
			$parser->setStrictMode(true);
		}
		$html = trim($parser->text($text));

		if ($markers) {
			$html = strtr($html, $markers);
		}
		return $html;
	}
}
