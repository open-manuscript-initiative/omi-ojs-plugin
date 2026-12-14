<?php
namespace APP\plugins\generic\studioIntegration\classes\Core;

/** A versioned, deliberately small SVG transport profile. Admission never rewrites bytes. */
final class StaticSvgDocument
{
    public const PROFILE = 'omi-svg-static/1';
    public const MAX_BYTES = 4194304;
    private const SVG = 'http://www.w3.org/2000/svg';
    private const XML = 'http://www.w3.org/XML/1998/namespace';
    private const XMLNS = 'http://www.w3.org/2000/xmlns/';
    private const XLINK = 'http://www.w3.org/1999/xlink';
    private const NUMBER = '[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d+)?';
    private const ID = '/^[A-Za-z0-9_][A-Za-z0-9_.:-]{0,255}$/D';
    private array $profile;
    private int $geometry = 0;
    private array $ids = [], $elements = [], $edges = [], $references = [], $weights = [], $maskWork = [], $heights = [];

    private function __construct()
    {
        $this->profile = json_decode(file_get_contents(dirname(__DIR__, 2) . '/schemas/omi-svg-static-v1.json'), true, 64, JSON_THROW_ON_ERROR);
        if (($this->profile['profile'] ?? null) !== self::PROFILE) throw new \RuntimeException('SVG profile installation is incomplete.');
    }

    /** @return array{width:float,height:float} */
    public static function validate(string $bytes): array
    {
        return (new self())->inspect($bytes);
    }

    private static function invalid(string $detail): never
    {
        throw new \InvalidArgumentException('SVG does not satisfy ' . self::PROFILE . ': ' . $detail);
    }

    private function preflight(string $source): void
    {
        if (strlen($source) < 1 || strlen($source) > self::MAX_BYTES || !preg_match('//u', $source) ||
            str_contains($source, "\0") || preg_match('/<!DOCTYPE|<!ENTITY/i', $source)) {
            self::invalid('bounded UTF-8 XML without declarations is required.');
        }
        $cursor = $depth = $count = 0;
        while (($start = strpos($source, '<', $cursor)) !== false) {
            if (++$count > $this->profile['limits']['maxNodes'] * 2) self::invalid('too many XML nodes.');
            if (substr($source, $start, 4) === '<!--') {
                $end = strpos($source, '-->', $start + 4);
                if ($end !== false) $end += 2;
            } elseif (substr($source, $start, 9) === '<![CDATA[') {
                $end = strpos($source, ']]>', $start + 9);
                if ($end !== false) $end += 2;
            } elseif (substr($source, $start, 2) === '<?') {
                $end = strpos($source, '?>', $start + 2);
                if ($end !== false) $end++;
                $prefix = substr($source, 0, $start);
                if (!in_array($prefix, ['', "\xef\xbb\xbf"], true) ||
                    !preg_match('/^<\?xml\s+version=["\']1\.0["\'](?:\s+encoding=["\']UTF-8["\'])?(?:\s+standalone=["\'](?:yes|no)["\'])?\s*\?>$/iD', substr($source, $start, $end === false ? null : $end - $start + 1))) {
                    self::invalid('processing instructions and non-UTF-8 declarations are forbidden.');
                }
            } else {
                $end = $start + 1;
                $quote = '';
                for ($size = strlen($source); $end < $size; $end++) {
                    $character = $source[$end];
                    if ($quote !== '') { if ($character === $quote) $quote = ''; }
                    elseif ($character === '"' || $character === "'") $quote = $character;
                    elseif ($character === '>') break;
                }
                if (($source[$start + 1] ?? '') === '/') $depth--;
                elseif (!str_ends_with(rtrim(substr($source, $start, $end - $start)), '/')) $depth++;
                if ($depth < 0 || $depth > $this->profile['limits']['maxDepth']) self::invalid('XML nesting exceeds the limit.');
            }
            if ($end === false || $end < $start || $end >= strlen($source) || $source[$end] !== '>') self::invalid('incomplete XML.');
            $cursor = $end + 1;
        }
    }

    private function inspect(string $bytes): array
    {
        $this->preflight($bytes);
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $dom = new \DOMDocument();
        $dom->resolveExternals = false;
        $dom->substituteEntities = false;
        try {
            $loaded = $dom->loadXML($bytes, LIBXML_NONET | LIBXML_COMPACT);
            $errors = libxml_get_errors();
            if (!$loaded || $errors || $dom->doctype || $dom->xmlVersion !== '1.0') self::invalid('malformed XML.');
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $root = $dom->documentElement;
        if (!$root || $root->localName !== 'svg' || $root->namespaceURI !== self::SVG) self::invalid('an SVG namespace root is required.');
        foreach ($dom->childNodes as $node) {
            if ($node === $root || $node->nodeType === XML_COMMENT_NODE ||
                ($node->nodeType === XML_TEXT_NODE && trim($node->nodeValue) === '')) continue;
            self::invalid('unexpected document node.');
        }
        $xpath = new \DOMXPath($dom);
        $queue = [[$root, 0]];
        $nodes = $text = 0;
        while ($queue) {
            [$node, $depth] = array_pop($queue);
            if (++$nodes > $this->profile['limits']['maxNodes'] || $depth >= $this->profile['limits']['maxDepth']) self::invalid('too many or deeply nested nodes.');
            if ($node->nodeType === XML_COMMENT_NODE) continue;
            if ($node->nodeType === XML_TEXT_NODE || $node->nodeType === XML_CDATA_SECTION_NODE) {
                if (trim($node->nodeValue) !== '' && !in_array($node->parentNode->localName, $this->profile['textElements'], true)) self::invalid('unexpected text content.');
                $text += strlen($node->nodeValue);
                if ($text > $this->profile['limits']['maxTextBytes']) self::invalid('text exceeds the limit.');
                continue;
            }
            if (!($node instanceof \DOMElement) || $node->namespaceURI !== self::SVG || !in_array($node->localName, $this->profile['elements'], true)) self::invalid('active or unsupported element.');
            if ($node->attributes->length > $this->profile['limits']['maxAttributes']) self::invalid('too many attributes.');
            // PHP DOM does not expose xmlns declarations in attributes; inspect their resolved values explicitly.
            foreach ($xpath->query('namespace::*', $node) as $namespace) {
                if (!in_array($namespace->nodeValue, [self::SVG, self::XML, self::XLINK], true)) self::invalid('foreign namespace declaration.');
            }
            $key = spl_object_id($node);
            $this->elements[$key] = $node;
            $this->edges[$key] = [];
            $before = $this->geometry;
            $href = null;
            foreach ($node->attributes as $attribute) {
                $name = $attribute->localName;
                $value = $attribute->value;
                if ($attribute->namespaceURI === self::XMLNS) continue;
                if ($attribute->namespaceURI === self::XML) {
                    if ($name === 'space' && in_array($value, ['default', 'preserve'], true)) continue;
                    if ($name === 'lang' && preg_match('/^[A-Za-z0-9-]{1,64}$/D', $value)) continue;
                    self::invalid('unsupported XML attribute.');
                }
                if ($attribute->namespaceURI === self::XLINK && $name === 'href') {
                    if ($href !== null && $href !== $value) self::invalid('conflicting gradient references.');
                    $href = $value;
                    $this->attribute($node, 'href', $value);
                    continue;
                }
                if ($attribute->namespaceURI || preg_match('/^on/i', $name)) self::invalid('active or foreign attribute.');
                if ($name === 'href') {
                    if ($href !== null && $href !== $value) self::invalid('conflicting gradient references.');
                    $href = $value;
                }
                if (preg_match('/^(?:data|aria)-[a-z][a-z0-9-]*$/D', $name)) {
                    if (strlen($value) > $this->profile['limits']['maxStyleBytes']) self::invalid('metadata attribute is too large.');
                    continue;
                }
                $this->attribute($node, $name, $value);
            }
            $this->weights[$key] = max(1, $this->geometry - $before);
            foreach ($node->childNodes as $child) {
                $queue[] = [$child, $depth + 1];
                if ($child instanceof \DOMElement) $this->edges[$key][] = spl_object_id($child);
            }
            if ($node->localName === 'svg') $this->viewport($node);
        }
        $viewport = $this->viewport($root);
        // A mask may be defined at the root and referenced from a larger nested viewport.
        // Conservatively bound both physical and user-space extents across the document.
        $maskViewport = $viewport;
        foreach ($this->elements as $element) {
            if ($element->localName !== 'svg') continue;
            $dimensions = $this->viewport($element);
            $box = $element->hasAttribute('viewBox') ? $this->numbers($element->getAttribute('viewBox'), false) : [];
            $maskViewport['width'] = max($maskViewport['width'], $dimensions['width'], $box[2] ?? 0);
            $maskViewport['height'] = max($maskViewport['height'], $dimensions['height'], $box[3] ?? 0);
        }
        $maskRegions = [];
        foreach ($this->elements as $key => $element) {
            if ($element->localName === 'mask') $maskRegions[$key] = $this->maskRegion($element, $maskViewport);
        }
        foreach ($this->references as [$source, $target, $types]) {
            $element = $this->ids[$target] ?? null;
            if (!$element || !in_array($element->localName, $types, true)) self::invalid('missing or incompatible local reference.');
            $this->edges[$source][] = spl_object_id($element);
            if ($types === ['mask']) $this->maskWork[$source] = ($this->maskWork[$source] ?? 0) + $maskRegions[spl_object_id($element)];
        }
        $active = $costs = $work = [];
        foreach (array_keys($this->elements) as $key) $this->cost($key, 0, $active, $costs, $work);
        return $viewport;
    }

    private function numeric(string $value, bool $charge = true): float
    {
        $number = (float)$value;
        if (!is_finite($number) || abs($number) > $this->profile['limits']['maxCoordinate']) self::invalid('coordinates must be finite and bounded.');
        if ($charge && ++$this->geometry > $this->profile['limits']['maxGeometryValues']) self::invalid('geometry exceeds the limit.');
        return $number;
    }

    private function numbers(string $value, bool $charge = true): array
    {
        preg_match_all('/' . self::NUMBER . '/', $value, $matches, PREG_OFFSET_CAPTURE);
        $values = [];
        $end = 0;
        foreach ($matches[0] as [$part, $position]) {
            if (!preg_match('/^[\s,]*$/D', substr($value, $end, $position - $end))) self::invalid('invalid numeric value.');
            $values[] = $this->numeric($part, $charge);
            $end = $position + strlen($part);
        }
        if (!preg_match('/^[\s,]*$/D', substr($value, $end))) self::invalid('invalid numeric value.');
        return $values;
    }

    private function lengths(string $value, bool $charge = true): array
    {
        preg_match_all('/(' . self::NUMBER . ')(px|pt|pc|in|cm|mm|q|%)?/i', $value, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $values = [];
        $end = 0;
        foreach ($matches as $match) {
            [$part, $position] = $match[0];
            if (!preg_match('/^[\s,]*$/D', substr($value, $end, $position - $end))) self::invalid('unsupported length.');
            $values[] = [$this->numeric($match[1][0], $charge), strtolower($match[2][0] ?? '')];
            $end = $position + strlen($part);
        }
        if (!preg_match('/^[\s,]*$/D', substr($value, $end))) self::invalid('unsupported length.');
        return $values;
    }

    private function reference(\DOMElement $node, string $value, array $types, bool $url): void
    {
        $pattern = $url ? '/^url\(\s*(["\']?)(#[A-Za-z0-9_][A-Za-z0-9_.:-]{0,255})\1\s*\)$/iD' : '/^(#[A-Za-z0-9_][A-Za-z0-9_.:-]{0,255})$/D';
        if (!preg_match($pattern, trim($value), $match)) self::invalid('only exact local references are allowed.');
        $id = substr($match[$url ? 2 : 1], 1);
        $this->references[] = [spl_object_id($node), $id, $types];
    }

    private function color(string $value): void
    {
        if (preg_match('/^(?:[A-Za-z]{1,64}|#[a-fA-F0-9]{3}(?:[a-fA-F0-9]{1}|[a-fA-F0-9]{3}|[a-fA-F0-9]{5})?)$/D', $value)) return;
        if (!preg_match('/^(rgb|rgba|hsl|hsla)\(([0-9.,%+\s-]+)\)$/iD', $value, $match)) self::invalid('unsupported color.');
        $values = $this->numbers(str_replace('%', '', $match[2]));
        if (count($values) !== (str_ends_with(strtolower($match[1]), 'a') ? 4 : 3)) self::invalid('invalid color channels.');
    }

    private function attribute(\DOMElement $node, string $name, string $value): void
    {
        $rule = $this->profile['attributes'][$name] ?? null;
        if (!$rule || strlen($value) > $this->profile['limits']['maxAttributeBytes']) self::invalid('unsupported or oversized attribute.');
        if ($rule === 'id' && $value !== trim($value)) self::invalid('IDs must preserve exact local references.');
        $value = trim($value);
        if ($rule === 'style') {
            if (strlen($value) > $this->profile['limits']['maxStyleBytes'] || preg_match('~[\\\\@!{}]|/\*|\*/~', $value)) self::invalid('unsupported inline style.');
            $seen = [];
            $parts = explode(';', $value);
            if (end($parts) === '') array_pop($parts);
            foreach ($parts as $part) {
                if (!preg_match('/^\s*([a-z-]+)\s*:\s*(.+?)\s*$/D', $part, $match) || !in_array($match[1], $this->profile['presentation'], true) || isset($seen[$match[1]])) self::invalid('unsupported or duplicate style property.');
                $seen[$match[1]] = true;
                $this->attribute($node, $match[1], $match[2]);
            }
        } elseif ($rule === 'id') {
            if (!preg_match(self::ID, $value) || isset($this->ids[$value])) self::invalid('invalid or duplicate ID.');
            $this->ids[$value] = $node;
        } elseif ($rule === 'class') {
            if (!preg_match('/^[A-Za-z0-9_\s-]{0,4096}$/D', $value)) self::invalid('invalid class.');
        } elseif ($rule === 'href') {
            if (!in_array($node->localName, ['linearGradient', 'radialGradient'], true)) self::invalid('href is limited to gradients.');
            $this->reference($node, $value, ['linearGradient', 'radialGradient'], false);
        } elseif (str_starts_with($rule, 'reference:')) {
            if ($value !== 'none') $this->reference($node, $value, [substr($rule, 10)], true);
        } elseif ($rule === 'paint') {
            if (preg_match('/^url\(/i', $value)) $this->reference($node, $value, ['linearGradient', 'radialGradient'], true);
            else $this->color($value);
        } elseif ($rule === 'color') $this->color($value);
        elseif (str_starts_with($rule, 'enum:')) {
            if (!in_array($value, explode(',', substr($rule, 5)), true)) self::invalid('unsupported attribute value.');
        } elseif (str_starts_with($rule, 'tokens:')) {
            $allowed = explode(',', substr($rule, 7));
            $tokens = preg_split('/\s+/', $value);
            if (!$tokens || count($tokens) > count($allowed) || count(array_unique($tokens)) !== count($tokens) || array_diff($tokens, $allowed)) self::invalid('unsupported token list.');
        } elseif ($rule === 'opacity') {
            $values = $this->lengths($value);
            if (count($values) !== 1 || !in_array($values[0][1], ['', '%'], true) || $values[0][0] < 0 || $values[0][0] > ($values[0][1] === '%' ? 100 : 1)) self::invalid('opacity/offset is outside its range.');
        } elseif (in_array($rule, ['length', 'lengths', 'lengths-or-none', 'length-or-normal', 'length-or-baseline'], true)) {
            if (($rule === 'lengths-or-none' && $value === 'none') || ($rule === 'length-or-normal' && $value === 'normal') ||
                ($rule === 'length-or-baseline' && in_array($value, ['baseline', 'sub', 'super'], true))) return;
            $values = $this->lengths($value);
            if (!$values || (!in_array($rule, ['lengths', 'lengths-or-none'], true) && count($values) !== 1)) self::invalid('unsupported length count.');
            if (in_array($name, ['r', 'rx', 'ry', 'width', 'height', 'stroke-width', 'font-size', 'textLength', 'fr'], true) && $values[0][0] < 0) self::invalid('negative size.');
        } elseif (in_array($rule, ['number', 'numbers', 'points', 'viewBox'], true)) {
            $values = $this->numbers($value);
            if (!$values || ($rule === 'number' && count($values) !== 1) || ($rule === 'points' && count($values) % 2 !== 0) ||
                ($rule === 'viewBox' && (count($values) !== 4 || $values[2] <= 0 || $values[3] <= 0))) self::invalid('invalid numeric geometry.');
        } elseif ($rule === 'path') $this->path($value);
        elseif ($rule === 'transform') $this->transform($value);
        elseif ($rule === 'aspect') {
            if (!preg_match('/^(?:none|x(?:Min|Mid|Max)Y(?:Min|Mid|Max)(?:\s+(?:meet|slice))?)$/D', $value)) self::invalid('unsupported aspect ratio.');
        } elseif ($rule === 'font-family') {
            if (!preg_match('/^[A-Za-z0-9 ,"\'_-]{1,256}$/D', $value)) self::invalid('unsupported font family.');
        } elseif ($rule === 'font-weight') {
            if (!preg_match('/^(?:normal|bold|bolder|lighter|inherit|[1-9][0-9]{0,3})$/D', $value)) self::invalid('unsupported font weight.');
        } else self::invalid('unknown profile rule.');
    }

    private function path(string $value): void
    {
        preg_match_all('/[AaCcHhLlMmQqSsTtVvZz]|' . self::NUMBER . '/', $value, $matches, PREG_OFFSET_CAPTURE);
        $tokens = [];
        $end = 0;
        foreach ($matches[0] as [$part, $position]) {
            if (!preg_match('/^[\s,]*$/D', substr($value, $end, $position - $end))) self::invalid('unsupported path command.');
            if (ctype_alpha($part) && ++$this->geometry > $this->profile['limits']['maxGeometryValues']) self::invalid('path command limit.');
            $tokens[] = ctype_alpha($part) ? $part : $this->numeric($part);
            $end = $position + strlen($part);
        }
        if (!preg_match('/^[\s,]*$/D', substr($value, $end))) self::invalid('invalid path.');
        if (!$tokens) return;
        if (!is_string($tokens[0]) || strtoupper($tokens[0]) !== 'M') self::invalid('path must begin with a move.');
        $arities = ['M' => 2, 'L' => 2, 'H' => 1, 'V' => 1, 'C' => 6, 'S' => 4, 'Q' => 4, 'T' => 2, 'A' => 7, 'Z' => 0];
        $cursor = 0;
        while ($cursor < count($tokens)) {
            $command = $tokens[$cursor++];
            if (!is_string($command)) self::invalid('path is missing a command.');
            $arity = $arities[strtoupper($command)];
            $start = $cursor;
            while ($cursor < count($tokens) && !is_string($tokens[$cursor])) $cursor++;
            $count = $cursor - $start;
            if ($arity === 0 ? $count !== 0 : $count < $arity || $count % $arity !== 0) self::invalid('path command arity is invalid.');
            if (strtoupper($command) === 'A') for ($i = $start; $i < $cursor; $i += 7) {
                if ($tokens[$i] < 0 || $tokens[$i + 1] < 0 || !in_array($tokens[$i + 3], [0.0, 1.0], true) || !in_array($tokens[$i + 4], [0.0, 1.0], true)) self::invalid('invalid arc flags/radii.');
            }
        }
    }

    private function transform(string $value): void
    {
        preg_match_all('/([A-Za-z]+)\s*\(([^()]*)\)/', $value, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $end = 0;
        $arities = ['matrix' => [6], 'translate' => [1, 2], 'scale' => [1, 2], 'rotate' => [1, 3], 'skewX' => [1], 'skewY' => [1]];
        foreach ($matches as $match) {
            [$part, $position] = $match[0];
            if (!preg_match('/^[\s,]*$/D', substr($value, $end, $position - $end)) || !in_array(count($this->numbers($match[2][0])), $arities[$match[1][0]] ?? [], true)) self::invalid('unsupported transform.');
            $end = $position + strlen($part);
        }
        if (!preg_match('/^[\s,]*$/D', substr($value, $end))) self::invalid('invalid transform.');
    }

    private function viewport(\DOMElement $node): array
    {
        $box = $node->hasAttribute('viewBox') ? $this->numbers($node->getAttribute('viewBox'), false) : null;
        $units = ['' => 1, 'px' => 1, 'pt' => 96 / 72, 'pc' => 16, 'in' => 96, 'cm' => 96 / 2.54, 'mm' => 96 / 25.4, 'q' => 96 / 101.6];
        $size = [];
        foreach (['width', 'height'] as $i => $name) {
            $value = $node->getAttribute($name);
            $parsed = $value === '' ? null : $this->lengths($value, false)[0];
            $amount = $parsed && $parsed[1] !== '%' ? $parsed[0] * $units[$parsed[1]] : ($box[$i + 2] ?? null);
            if ($amount === null || !is_finite($amount) || $amount <= 0 || $amount > $this->profile['limits']['maxViewportEdge']) self::invalid('viewport dimensions exceed the limit.');
            $size[] = $amount;
        }
        if ($size[0] * $size[1] > $this->profile['limits']['maxViewportPixels']) self::invalid('viewport area exceeds the limit.');
        return ['width' => (float)$size[0], 'height' => (float)$size[1]];
    }

    private function maskRegion(\DOMElement $node, array $viewport): float
    {
        $object = $node->getAttribute('maskUnits') !== 'userSpaceOnUse';
        $unitScale = ['' => 1, 'px' => 1, 'pt' => 96 / 72, 'pc' => 16, 'in' => 96, 'cm' => 96 / 2.54, 'mm' => 96 / 25.4, 'q' => 96 / 101.6];
        $resolved = [];
        foreach (['x', 'y', 'width', 'height'] as $index => $name) {
            $value = $node->getAttribute($name);
            $lengths = $this->lengths($value === '' ? ($index < 2 ? '-10%' : '120%') : $value, false);
            if (count($lengths) !== 1) self::invalid('invalid mask region.');
            [$number, $unit] = $lengths[0];
            $edge = $viewport[$index % 2 === 0 ? 'width' : 'height'];
            if ($object) {
                if (!in_array($unit, ['', '%'], true)) self::invalid('unsupported mask fraction.');
                $fraction = $unit === '%' ? $number / 100 : $number;
                if (abs($fraction) > $this->profile['limits']['maxMaskFraction']) self::invalid('mask fraction exceeds the limit.');
                $pixels = $fraction * $edge;
            } else {
                $pixels = $unit === '%' ? $number * $edge / 100 : $number * $unitScale[$unit];
                if ($index < 2 && abs($pixels) > $edge * $this->profile['limits']['maxMaskFraction']) self::invalid('mask position exceeds the limit.');
            }
            if ($index >= 2 && ($pixels <= 0 || $pixels > $this->profile['limits']['maxMaskEdge'])) self::invalid('mask edge exceeds the limit.');
            $resolved[] = $pixels;
        }
        $area = $resolved[2] * $resolved[3];
        if ($area > $this->profile['limits']['maxMaskPixels']) self::invalid('mask area exceeds the limit.');
        return (float)$area;
    }

    private function cost(int $key, int $depth, array &$active, array &$costs, array &$work): int
    {
        if (isset($active[$key])) self::invalid('cyclic references.');
        if ($depth > $this->profile['limits']['maxReferenceDepth']) self::invalid('reference graph is too deep.');
        if (isset($costs[$key])) {
            if ($depth + $this->heights[$key] > $this->profile['limits']['maxReferenceDepth']) self::invalid('reference graph is too deep.');
            return $costs[$key];
        }
        $active[$key] = true;
        $total = $this->weights[$key] ?? 1;
        $pixels = $this->maskWork[$key] ?? 0;
        $height = 0;
        foreach ($this->edges[$key] ?? [] as $child) {
            $total += $this->cost($child, $depth + 1, $active, $costs, $work);
            $pixels += $work[$child] ?? 0;
            $height = max($height, $this->heights[$child] + 1);
            if ($pixels > $this->profile['limits']['maxMaskWork']) self::invalid('mask processing exceeds the limit.');
            if ($total > $this->profile['limits']['maxExpandedCost']) self::invalid('referenced geometry exceeds the limit.');
        }
        if ($pixels > $this->profile['limits']['maxMaskWork']) self::invalid('mask processing exceeds the limit.');
        if ($depth + $height > $this->profile['limits']['maxReferenceDepth']) self::invalid('reference graph is too deep.');
        $this->heights[$key] = $height;
        $work[$key] = $pixels;
        unset($active[$key]);
        return $costs[$key] = $total;
    }
}
