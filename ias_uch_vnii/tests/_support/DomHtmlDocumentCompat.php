<?php

declare(strict_types=1);

/**
 * PHP 8.3 compatibility shim for symfony/dom-crawler v8.x (which uses PHP 8.4 Dom\HTMLDocument).
 * Loaded ONLY by tests/_bootstrap.php when PHP_VERSION_ID < 80400 and native \Dom\HTMLDocument is absent.
 * On PHP 8.4+ this file is never required and native ext-dom HTML5 parser is used directly.
 */

namespace Dom;

if (!defined('Dom\\HTML_NO_DEFAULT_NS')) {
    define('Dom\\HTML_NO_DEFAULT_NS', 0);
}

if (!class_exists(Node::class, false)) {
    class Node
    {
    }
}

if (!class_exists(CharacterData::class, false)) {
    class CharacterData extends Node
    {
        public string $data = '';

        public function __construct(string $data = '')
        {
            $this->data = $data;
        }
    }
}

if (!class_exists(Text::class, false)) {
    class Text extends CharacterData
    {
    }
}

if (!class_exists(Comment::class, false)) {
    class Comment extends CharacterData
    {
    }
}

if (!class_exists(CDATASection::class, false)) {
    class CDATASection extends CharacterData
    {
    }
}

if (!class_exists(ProcessingInstruction::class, false)) {
    class ProcessingInstruction extends CharacterData
    {
        public string $target = '';

        public function __construct(string $target = '', string $data = '')
        {
            parent::__construct($data);
            $this->target = $target;
        }
    }
}

if (!class_exists(Attr::class, false)) {
    class Attr
    {
        public string $name;
        public string $value;

        public function __construct(string $name, string $value)
        {
            $this->name = $name;
            $this->value = $value;
        }
    }
}

if (!class_exists(Element::class, false)) {
    class Element extends Node
    {
        public string $tagName;
        /** @var list<Attr> */
        public array $attributes = [];
        /** @var list<Node> */
        public array $childNodes = [];

        public function __construct(string $tagName)
        {
            $this->tagName = $tagName;
        }
    }
}

if (!class_exists(HTMLDocument::class, false)) {
    class HTMLDocument
    {
        public string $inputEncoding = 'UTF-8';
        public ?Element $documentElement = null;

        public static function createFromString(
            string $source,
            int $options = 0,
            ?string $overrideEncoding = null
        ): self {
            $charset = ($overrideEncoding !== null && trim($overrideEncoding) !== '')
                ? trim($overrideEncoding)
                : 'UTF-8';

            $doc = new self();
            $doc->inputEncoding = $charset;

            $dom = new \DOMDocument('1.0', $charset);
            $prevErrors = libxml_use_internal_errors(true);

            $html = $source;
            if (trim($html) === '') {
                $html = '<!DOCTYPE html><html><head></head><body></body></html>';
            }

            // Preserve UTF-8 characters (Cyrillic etc.) in libxml2's HTML4 parser.
            $encoded = $html;
            if (function_exists('mb_encode_numericentity')) {
                $converted = @mb_encode_numericentity($html, [0x80, 0x10FFFF, 0, 0x1FFFFF], $charset);
                if (is_string($converted)) {
                    $encoded = $converted;
                }
            }

            $dom->loadHTML($encoded, \LIBXML_NOERROR | \LIBXML_NOWARNING);
            libxml_clear_errors();
            libxml_use_internal_errors($prevErrors);

            if ($dom->documentElement instanceof \DOMElement) {
                $doc->documentElement = self::convertElement($dom->documentElement);
            } else {
                $doc->documentElement = new Element('html');
            }

            return $doc;
        }

        private static function convertElement(\DOMElement $source): Element
        {
            $el = new Element(strtolower($source->tagName));
            if ($source->hasAttributes()) {
                foreach ($source->attributes as $attr) {
                    if ($attr instanceof \DOMAttr) {
                        $el->attributes[] = new Attr($attr->name, (string) $attr->value);
                    }
                }
            }
            foreach ($source->childNodes as $child) {
                $converted = self::convertNode($child);
                if ($converted !== null) {
                    $el->childNodes[] = $converted;
                }
            }

            return $el;
        }

        private static function convertNode(\DOMNode $node): ?Node
        {
            if ($node instanceof \DOMElement) {
                return self::convertElement($node);
            }
            if ($node instanceof \DOMCdataSection) {
                return new CDATASection((string) $node->data);
            }
            if ($node instanceof \DOMText) {
                return new Text((string) $node->data);
            }
            if ($node instanceof \DOMComment) {
                return new Comment((string) $node->data);
            }
            if ($node instanceof \DOMProcessingInstruction) {
                return new ProcessingInstruction((string) $node->target, (string) $node->data);
            }

            return null;
        }
    }
}
