<?php
require_once dirname(__DIR__) . '/lib/Parsedown.php';
require_once __DIR__ . '/routes.php';

/** PageCore's Markdown dialect, shared by rendering and media reference inspection. */
final class PagecoreMarkdown extends Parsedown {
    private ?array $destinations = null;

    public function __construct() {
        $this->BlockTypes['p'] = array('Pdf');
        $this->BlockTypes['P'] = array('Pdf');
        $this->setBreaksEnabled(false);
        $this->setSafeMode(true);
        $this->setUrlsLinked(false);
    }

    public static function pdfDirective(string $url, string $caption): string {
        $caption = str_replace(array("\r", "\n"), ' ', $caption);
        return 'pdf:' . $url . ' "' . addcslashes($caption, "\\\"") . '"';
    }

    protected function blockPdf(array $line): ?array {
        if (!preg_match('~^pdf:\s*(/[^\s"<>\x00-\x1f]+\.pdf)(?:[ \t]+(.*?))?[ \t]*$~iD', $line['text'], $matches)) {
            return null;
        }
        $url = $matches[1];
        if (!PagecoreRoutes::isLocalRoute($url)) { return null; }
        $caption = $matches[2] ?? '';
        if (str_starts_with($caption, '"') && str_ends_with($caption, '"') && strlen($caption) >= 2) {
            $caption = strtr(substr($caption, 1, -1), array('\\' . '\\' => '\\', '\\' . '"' => '"'));
        } elseif (str_starts_with($caption, '&quot;') && str_ends_with($caption, '&quot;') && strlen($caption) >= 12) {
            $caption = html_entity_decode(substr($caption, 6, -6), ENT_QUOTES, 'UTF-8');
        } elseif ($caption !== '') {
            return null;
        }
        if ($caption === '') { $caption = basename($url, '.pdf'); }
        return array('element' => array(
            'name' => 'figure', 'attributes' => array('class' => 'pdf-embed'),
            'elements' => array(
                array('name' => 'object', 'attributes' => array(
                    'data' => $url, 'type' => 'application/pdf', 'width' => '100%', 'height' => '640', 'aria-label' => $caption,
                ), 'text' => '', 'autobreak' => false),
                array('name' => 'figcaption', 'attributes' => array('class' => 'pdf-download'),
                    'element' => array('name' => 'a', 'attributes' => array('href' => $url, 'download' => ''),
                        'text' => 'Download PDF: ' . $caption),
                    'autobreak' => false),
            ),
        ));
    }

    public function mediaDestinations(string $markdown): array {
        $this->destinations = array();
        try {
            $this->text($markdown);
            return array_values(array_unique($this->destinations));
        } finally {
            $this->destinations = null;
        }
    }

    protected function element(array $element) {
        if ($this->destinations !== null) {
            $attribute = match ($element['name'] ?? '') {
                'a' => 'href', 'img' => 'src', 'object' => 'data', default => null,
            };
            if ($attribute !== null && isset($element['attributes'][$attribute])) {
                $this->destinations[] = $element['attributes'][$attribute];
            }
        }
        return parent::element($element);
    }
}
