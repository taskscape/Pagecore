<?php
require dirname(__DIR__) . '/cms/modules/media-references.php';

$failures = array();
function media_reference_check($condition, $message) { global $failures; if (!$condition) { $failures[] = $message; } }

$url = '/cms/media-file.php?path=2026%2F08%2Fphoto.png';
$markdown = "![Photo]($url \"Caption\")\n\npdf:/cms/media-file.php?path=docs%2Fguide.pdf \"Guide\"\n";
media_reference_check(PagecoreMediaReferences::matches($markdown, array($url)), 'Exact image destination was not detected.');
media_reference_check(PagecoreMediaReferences::matches($markdown, array('/cms/media-file.php?path=docs%2Fguide.pdf')), 'Exact PDF destination was not detected.');
media_reference_check(!PagecoreMediaReferences::matches($markdown, array($url . '.backup')), 'Substring-only reference produced a false match.');
media_reference_check(!PagecoreMediaReferences::matches('Plain text ' . $url, array($url)), 'Plain text was incorrectly treated as a declared media reference.');
$reference = "![Hero][cover]\n\n[cover]: /cms/media-file.php?view=1&path=2026%2f08%2fphoto.png\n";
media_reference_check(PagecoreMediaReferences::matches($reference, array($url)), 'A rendered reference image and equivalent upload path were missed.');
$postUrl = 'https://example.test/blog/post/example/';
$absoluteMedia = 'https://example.test/cms/media-file.php?path=2026%2F08%2Fphoto.png';
foreach (array('/cms/./media-file.php?path=2026%2F08%2Fphoto.png',
    '../../../cms/%2e/media-file.php?view=1&path=2026/08/photo.png',
    '//EXAMPLE.test:443/cms/media-file.php?path=2026/08/photo.png') as $equivalent) {
    media_reference_check(PagecoreMediaReferences::identity($equivalent, $postUrl) === $absoluteMedia,
        'Rendered URL did not resolve to the managed endpoint: ' . $equivalent);
}
media_reference_check(PagecoreMediaReferences::identity('https://elsewhere.test/cms/media-file.php?path=2026/08/photo.png', $postUrl) !== $absoluteMedia,
    'Resolving a reference must not turn a remote endpoint into a local asset.');
media_reference_check(PagecoreMediaReferences::matches("[cover][]\n\n[cover]: $url\n", array($url)), 'A collapsed reference link was missed.');
media_reference_check(PagecoreMediaReferences::matches("[cover]\n\n[cover]: $url\n", array($url)), 'A shortcut reference link was missed.');
media_reference_check(!PagecoreMediaReferences::matches("[unused]: $url\n\nAn unused definition.", array($url)), 'An unused definition blocked deletion.');
media_reference_check(!PagecoreMediaReferences::matches("    ![photo]($url)\n", array($url)), 'An example in a code block blocked deletion.');
$static = '/uploads/2026/08/photo.png';
media_reference_check(PagecoreMediaReferences::matches("![Photo][cover]\n\n[cover]: $static?rev=1\n", array($static)),
    'A cache-busting query hid a reference to the same static upload.');
$featured = "---\ntitle: Example\nimage: \"$url\"\n---\nUnlinked body\n";
media_reference_check(PagecoreMediaReferences::matches($featured, array($url)), 'The featured image in front matter was not detected.');
media_reference_check(!PagecoreMediaReferences::matches("---\ntitle: $url\n---\nBody", array($url)), 'An unrelated metadata value was treated as a declared media reference.');

$parser = new PagecoreMarkdown();
$caption = 'Safety & *operations* "plan" \ notes &quot;';
$pdf = '/cms/media-file.php?path=docs%2Fguide.pdf';
$html = $parser->text(PagecoreMarkdown::pdfDirective($pdf, $caption));
media_reference_check(str_contains($html, '<figure class="pdf-embed">') && str_contains($html, '<a href="' . $pdf . '" download'),
    'A media-picker PDF directive did not produce both an embed and a download.');
media_reference_check(str_contains($html, 'aria-label="' . htmlspecialchars($caption, ENT_QUOTES, 'UTF-8') . '"')
    && str_contains($html, 'Download PDF: ' . htmlspecialchars($caption, ENT_NOQUOTES, 'UTF-8') . '</a>'),
    'The renderer did not preserve the exact caption with one level of HTML escaping.');
media_reference_check(!str_contains($parser->text("~~~\npdf:$pdf\n~~~"), '<object'), 'A directive inside a fenced example rendered an embed.');

if ($failures) { fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL); exit(1); }
echo "Media reference checks passed.\n";
