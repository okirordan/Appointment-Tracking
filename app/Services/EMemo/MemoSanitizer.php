<?php

namespace App\Services\EMemo;

use HTMLPurifier;
use HTMLPurifier_Config;

/**
 * Cleans memo bodies on the server. The editor in the browser is never
 * trusted: whatever it sends is reduced to an allow-list of formatting tags
 * (paragraphs, emphasis, lists, simple tables, quotes). Scripts, event
 * handlers, styles, links, images, iframes and forms are removed.
 */
class MemoSanitizer
{
    private const ALLOWED = 'p,br,strong,b,em,i,u,s,blockquote,ul,ol[type|start],li,'
        .'table,thead,tbody,tr,th[colspan|rowspan],td[colspan|rowspan],h3,h4';

    private ?HTMLPurifier $purifier = null;

    public function clean(?string $html): string
    {
        $html = (string) $html;
        if (trim($html) === '') {
            return '';
        }

        return trim($this->purifier()->purify($html));
    }

    /** Plain text for search, notifications-free previews and empty checks. */
    public function text(string $cleanHtml): string
    {
        $text = preg_replace('/<\/(p|li|tr|h3|h4|blockquote)>|<br\s*\/?>/i', "\n", $cleanHtml) ?? '';
        $text = preg_replace('/<\/t[dh]>/i', ' ', $text) ?? '';
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace("/[ \t\x{00A0}]+/u", ' ', $text) ?? '';
        $text = preg_replace("/ *\n */", "\n", $text) ?? '';

        return trim(preg_replace("/\n{3,}/", "\n\n", $text) ?? '');
    }

    private function purifier(): HTMLPurifier
    {
        if ($this->purifier !== null) {
            return $this->purifier;
        }

        $cache = storage_path('framework/cache/htmlpurifier');
        if (! is_dir($cache)) {
            @mkdir($cache, 0775, true);
        }

        $config = HTMLPurifier_Config::createDefault();
        $config->set('Core.Encoding', 'UTF-8');
        $config->set('HTML.Doctype', 'XHTML 1.0 Transitional');
        $config->set('HTML.Allowed', self::ALLOWED);
        $config->set('Attr.AllowedFrameTargets', []);
        $config->set('URI.Disable', true);
        $config->set('AutoFormat.RemoveEmpty', true);
        $config->set('Cache.SerializerPath', is_dir($cache) && is_writable($cache) ? $cache : null);
        $config->set('Cache.DefinitionImpl', is_dir($cache) && is_writable($cache) ? 'Serializer' : null);

        return $this->purifier = new HTMLPurifier($config);
    }
}
