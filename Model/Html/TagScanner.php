<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Model\Html;

/**
 * Finds the tags of given names in an HTML page, with their exact bytes, in one pass and without
 * building a document.
 *
 * It reads tags the way a browser's tokenizer does: quoted and unquoted attribute values, a `>` inside
 * a quoted value, any letter case, a slash before the end. Tags that only look like tags are not
 * reported: the content of script, style, textarea, title, noscript, xmp, iframe, noembed and noframes
 * elements, comments, and everything inside a template. For every reported tag it says whether a
 * picture element is open around it, and whether an element that carries one of the attributes the
 * caller names is (a container whose content is not the caller's to change).
 *
 * It never throws and never loops: every step moves forward, and input that ends in the middle of a
 * tag, a comment or one of those elements ends the scan there, as it ends the page for a browser. A
 * tag whose attributes are not written cleanly is reported as doubtful, for the caller to leave alone.
 */
class TagScanner
{
    private const SPACE = " \t\n\r\f";

    /** Elements whose content is text up to their own end tag. */
    private const TEXT_ELEMENTS = ['script' => true, 'style' => true, 'textarea' => true, 'title' => true,
        'noscript' => true, 'xmp' => true, 'iframe' => true, 'noembed' => true, 'noframes' => true];

    /** Elements that have no content and no end tag. */
    private const VOID_ELEMENTS = ['area' => true, 'base' => true, 'br' => true, 'col' => true, 'embed' => true,
        'hr' => true, 'img' => true, 'input' => true, 'link' => true, 'meta' => true, 'source' => true,
        'track' => true, 'wbr' => true];

    /**
     * The start tags of the given names, in page order.
     *
     * `start` and `end` are byte offsets: the tag is `substr($html, $start, $end - $start)`.
     * `attributes` holds every attribute by its lower-case name with its value as written (entities
     * are not decoded; an attribute without a value has ''); of a name written twice the first counts.
     *
     * A container is followed from its start tag to the end tag that closes it, counting the elements
     * of the same name inside. An end tag that is missing makes the container longer, never shorter.
     *
     * The loop is a tokenizer and stays in one piece: every branch reads or changes the same few
     * counters, and it runs once for every tag of every page.
     *
     * @param string $html
     * @param list<string> $names lower-case tag names
     * @param list<string> $containers lower-case attribute names that make an element a container
     * @return list<array{name:string, start:int, end:int, attributes:array<string, string>, inPicture:bool,
     *     inContainer:bool, doubtful:bool}>
     * @SuppressWarnings(PHPMD.CyclomaticComplexity)
     * @SuppressWarnings(PHPMD.NPathComplexity)
     */
    public function scan(string $html, array $names = ['img'], array $containers = []): array
    {
        $wanted = array_fill_keys($names, true);
        $marks = $this->present($html, $containers);
        $container = null;
        $containerDepth = 0;
        $tags = [];
        $length = strlen($html);
        $pictures = 0;
        $templates = 0;
        $at = 0;
        while ($at < $length && ($at = strpos($html, '<', $at)) !== false) {
            $next = $html[$at + 1] ?? '';
            if ($next === '!' || $next === '?') {
                $at = $this->afterComment($html, $at);
                if ($at < 0) {
                    break;
                }
                continue;
            }
            $closing = $next === '/';
            $nameAt = $at + ($closing ? 2 : 1);
            if ($nameAt >= $length || !ctype_alpha($html[$nameAt])) {
                $at = $closing ? $this->afterStrayEndTag($html, $nameAt) : $at + 1;
                if ($at < 0) {
                    break;
                }
                continue;
            }
            $nameLength = strcspn($html, self::SPACE . '/>', $nameAt);
            $name = strtolower(substr($html, $nameAt, $nameLength));
            $report = !$closing && $templates === 0 && isset($wanted[$name]);
            $opens = !$closing && $marks !== [] && $container === null && $templates === 0
                && !isset(self::VOID_ELEMENTS[$name]);
            $attributes = $report || $opens ? [] : null;
            $doubtful = false;
            $end = $this->tagEnd($html, $nameAt + $nameLength, $length, $attributes, $doubtful);
            if ($end < 0) {
                break;
            }
            if ($closing) {
                if ($name === 'picture' && $pictures > 0) {
                    $pictures--;
                } elseif ($name === 'template' && $templates > 0) {
                    $templates--;
                }
                if ($name === $container && --$containerDepth === 0) {
                    $container = null;
                }
                $at = $end;
                continue;
            }
            if ($report) {
                $tags[] = ['name' => $name, 'start' => $at, 'end' => $end, 'attributes' => $attributes,
                    'inPicture' => $pictures > 0, 'inContainer' => $container !== null, 'doubtful' => $doubtful];
            }
            if ($name === $container) {
                $containerDepth++;
            } elseif ($opens && array_intersect_key($attributes, array_flip($marks)) !== []) {
                $container = $name;
                $containerDepth = 1;
            }
            if ($name === 'picture') {
                $pictures++;
            } elseif ($name === 'template') {
                $templates++;
            } elseif ($name === 'plaintext' || isset(self::TEXT_ELEMENTS[$name])) {
                $end = $this->contentEnd($html, $end, $name);
                if ($end < 0) {
                    break;
                }
            }
            $at = $end;
        }
        return $tags;
    }

    /**
     * The attribute names of the list that the page holds at all, anywhere in its text.
     *
     * @param string $html
     * @param list<string> $attributes
     * @return list<string>
     */
    private function present(string $html, array $attributes): array
    {
        $present = [];
        foreach ($attributes as $attribute) {
            if (stripos($html, $attribute) !== false) {
                $present[] = $attribute;
            }
        }
        return $present;
    }

    /**
     * The offset after `</` before anything but a letter; -1 when it never ends.
     *
     * That is nothing for `</>`, and otherwise a comment up to `>`.
     *
     * @param string $html
     * @param int $at the offset after the `</`
     * @return int
     */
    private function afterStrayEndTag(string $html, int $at): int
    {
        $end = strpos($html, '>', $at);
        return $end === false ? -1 : $end + 1;
    }

    /**
     * The offset of the end tag that closes an element whose content is text; -1 when there is none.
     *
     * The content of a plaintext element is the rest of the page.
     *
     * @param string $html
     * @param int $at the offset after the element's start tag
     * @param string $name `plaintext` or one of TEXT_ELEMENTS
     * @return int
     */
    private function contentEnd(string $html, int $at, string $name): int
    {
        if ($name === 'plaintext') {
            return -1;
        }
        return $name === 'script' ? $this->scriptEnd($html, $at) : $this->textEnd($html, $at, $name);
    }

    /**
     * The offset after a comment; -1 when it never ends.
     *
     * What a browser treats as a comment counts as one: `<!…>` and `<?…>`.
     *
     * @param string $html
     * @param int $at the offset of its `<`
     * @return int
     */
    private function afterComment(string $html, int $at): int
    {
        if (substr_compare($html, '<!--', $at, 4) !== 0) {
            $end = strpos($html, '>', $at + 2);
            return $end === false ? -1 : $end + 1;
        }
        if (substr($html, $at + 4, 1) === '>') {
            return $at + 5;
        }
        if (substr($html, $at + 4, 2) === '->') {
            return $at + 6;
        }
        $end = strpos($html, '-->', $at + 4);
        $bang = strpos($html, '--!>', $at + 4);
        if ($bang !== false && ($end === false || $bang < $end)) {
            return $bang + 4;
        }
        return $end === false ? -1 : $end + 3;
    }

    /**
     * Reads the attributes of a tag and answers the offset after its `>`; -1 when the tag never ends.
     *
     * A tokenizer loop that stays in one piece: every branch moves the same offset forward.
     *
     * @param string $html
     * @param int $at the offset after the tag's name
     * @param int $length
     * @param array<string,string>|null $attributes filled when it is an array
     * @param bool $doubtful set when an attribute is not written cleanly
     * @return int
     * @SuppressWarnings(PHPMD.CyclomaticComplexity)
     * @SuppressWarnings(PHPMD.NPathComplexity)
     */
    private function tagEnd(string $html, int $at, int $length, ?array &$attributes, bool &$doubtful): int
    {
        if ($attributes === null) {
            // nothing to collect: a tag without a quote before its `>` ends at that `>`
            $plain = $at + strcspn($html, '"\'>', $at);
            if ($plain < $length && $html[$plain] === '>') {
                return $plain + 1;
            }
        }
        while (true) {
            $at += strspn($html, self::SPACE . '/', $at);
            if ($at >= $length) {
                return -1;
            }
            if ($html[$at] === '>') {
                return $at + 1;
            }
            $nameLength = 1 + strcspn($html, self::SPACE . '/>=', $at + 1);
            $name = substr($html, $at, $nameLength);
            $at += $nameLength;
            $value = '';
            $equals = $at + strspn($html, self::SPACE, $at);
            if ($equals < $length && $html[$equals] === '=') {
                $at = $equals + 1;
                $at += strspn($html, self::SPACE, $at);
                if ($at >= $length) {
                    return -1;
                }
                $quote = $html[$at];
                if ($quote === '"' || $quote === "'") {
                    $close = strpos($html, $quote, $at + 1);
                    if ($close === false) {
                        return -1;
                    }
                    $value = substr($html, $at + 1, $close - $at - 1);
                    $at = $close + 1;
                } elseif ($quote !== '>') {
                    $valueLength = strcspn($html, self::SPACE . '>', $at);
                    $value = substr($html, $at, $valueLength);
                    $at += $valueLength;
                    $doubtful = $doubtful || strpbrk($value, '"\'<=`') !== false;
                }
            }
            if ($attributes !== null) {
                $doubtful = $doubtful || strpbrk($name, '"\'<=`') !== false;
                $attributes[strtolower($name)] ??= $value;
            }
        }
    }

    /**
     * The offset of the end tag that closes a text element; -1 when there is none.
     *
     * @param string $html
     * @param int $at the offset after the element's start tag
     * @param string $name
     * @return int
     */
    private function textEnd(string $html, int $at, string $name): int
    {
        $tag = '</' . $name;
        $tagLength = strlen($tag);
        while (($at = stripos($html, $tag, $at)) !== false) {
            $after = $html[$at + $tagLength] ?? '';
            if ($after !== '' && strpos(self::SPACE . '/>', $after) !== false) {
                return $at;
            }
            $at += $tagLength;
        }
        return -1;
    }

    /**
     * The offset of the end tag that closes a script; -1 when there is none.
     *
     * A script may hold `<!--`, after which a `<script` makes the next `</script` part of the content,
     * until `-->`. That is how a browser reads it, and how inline scripts that write scripts rely on.
     *
     * @param string $html
     * @param int $at the offset after the script's start tag
     * @return int
     */
    private function scriptEnd(string $html, int $at): int
    {
        while (true) {
            $end = $this->textEnd($html, $at, 'script');
            if ($end < 0) {
                return -1;
            }
            $comment = strpos($html, '<!--', $at);
            if ($comment === false || $comment > $end) {
                return $end;
            }
            // inside `<!--`: 0 while a `</script` ends the script, 1 after a `<script` until its `</script`
            $nested = 0;
            $at = $comment + 2;
            while (true) {
                if (!preg_match('~-->|<(/?)script(?=[ \t\n\r\f/>])~i', $html, $found, PREG_OFFSET_CAPTURE, $at)) {
                    return -1;
                }
                [$token, $offset] = $found[0];
                $at = $offset + strlen($token);
                if ($token === '-->') {
                    break;
                }
                if ($found[1][0] === '') {
                    $nested = 1;
                } elseif ($nested === 0) {
                    return $offset;
                } else {
                    $nested = 0;
                }
            }
        }
    }
}
