<?php
/** Strict XML-RPC decoding and canonical encoding for the external gate. @license GPL-3.0-only */

/** Read element children, rejecting attributes, namespaces and mixed content. */
function pmssRutorrentRpcChildren(DOMNode $node): array
{
    $children = [];
    foreach ($node->childNodes as $child) {
        if ($child instanceof DOMElement && !$child->hasAttributes() && !$child->namespaceURI) {
            $children[] = $child;
        } elseif ($child->nodeType !== XML_TEXT_NODE || trim($child->nodeValue) !== '') {
            throw new UnexpectedValueException('Ambiguous XML-RPC structure');
        }
    }
    return $children;
}

/** Require the exact ordered children of one XML-RPC container. */
function pmssRutorrentRpcShape(DOMNode $node, array $names): array
{
    $children = pmssRutorrentRpcChildren($node);
    if (array_map(static function ($child) { return $child->nodeName; }, $children) !== $names) {
        throw new UnexpectedValueException('Unexpected XML-RPC structure');
    }
    return $children;
}

/** Scalar text cannot hide additional XML elements or entity references. */
function pmssRutorrentRpcText(DOMNode $node): string
{
    foreach ($node->childNodes as $child) {
        if (!in_array($child->nodeType, [XML_TEXT_NODE, XML_CDATA_SECTION_NODE], true)) {
            throw new UnexpectedValueException('Unexpected XML-RPC scalar');
        }
    }
    return $node->textContent;
}

/** Decode a bounded, typed value without PHP's optional XML-RPC extension. */
function pmssRutorrentRpcValue(DOMNode $node, int $depth = 0): array
{
    if ($depth > 12) throw new UnexpectedValueException('XML-RPC nesting');
    // An untyped value is an XML-RPC string, including an empty value.
    if (!$node->hasChildNodes() || !$node->getElementsByTagName('*')->length) {
        return ['string', pmssRutorrentRpcText($node)];
    }
    $children = pmssRutorrentRpcChildren($node);
    if (count($children) !== 1) throw new UnexpectedValueException('XML-RPC value type');
    $typed = $children[0];
    $type = $typed->nodeName;
    if ($type === 'array') {
        $data = pmssRutorrentRpcShape($typed, ['data'])[0];
        $values = [];
        foreach (pmssRutorrentRpcChildren($data) as $value) {
            if ($value->nodeName !== 'value') throw new UnexpectedValueException('XML-RPC array');
            $values[] = pmssRutorrentRpcValue($value, $depth + 1);
        }
        return [$type, $values];
    }
    if ($type === 'struct') {
        $values = [];
        foreach (pmssRutorrentRpcChildren($typed) as $member) {
            if ($member->nodeName !== 'member') throw new UnexpectedValueException('XML-RPC member');
            list($name, $value) = pmssRutorrentRpcShape($member, ['name', 'value']);
            $key = pmssRutorrentRpcText($name);
            if (array_key_exists($key, $values)) throw new UnexpectedValueException('Duplicate XML-RPC member');
            $values[$key] = pmssRutorrentRpcValue($value, $depth + 1);
        }
        return [$type, $values];
    }
    $text = pmssRutorrentRpcText($typed);
    if ($type === 'string' || ($type === 'base64' && base64_decode($text, true) !== false)
        || (in_array($type, ['int', 'i4', 'i8'], true) && preg_match('/^-?[0-9]{1,19}$/D', $text))) {
        return [$type, $text];
    }
    throw new UnexpectedValueException('Unsupported XML-RPC value');
}

/** Render only decoded values; no original client markup reaches a trusted call. */
function pmssRutorrentRpcValueXml(array $value): string
{
    list($type, $data) = $value;
    if ($type === 'array') {
        $text = '<data>'.implode('', array_map('pmssRutorrentRpcValueXml', $data)).'</data>';
    } elseif ($type === 'struct') {
        $text = '';
        foreach ($data as $name => $item) {
            $text .= '<member><name>'.htmlspecialchars($name, ENT_XML1, 'UTF-8').'</name>'
                .pmssRutorrentRpcValueXml($item).'</member>';
        }
    } else {
        $text = htmlspecialchars($data, ENT_XML1, 'UTF-8');
    }
    return '<value><'.$type.'>'.$text.'</'.$type.'></value>';
}

/** Reject DTDs/entities before parsing; restore process-wide libxml settings. */
function pmssRutorrentRpcTrustedBody(string $body, string $home): ?string
{
    if ($body === '' || strpos($body, "\0") !== false || preg_match('/<!DOCTYPE|<!ENTITY/i', $body) !== 0) return null;
    $previous = libxml_use_internal_errors(true);
    // Deprecated from PHP 8.0, where external entities are off by default; still needed before it.
    $entities = PHP_VERSION_ID < 80000 ? libxml_disable_entity_loader(true) : false;
    try {
        $xml = new DOMDocument();
        if (!$xml->loadXML($body, LIBXML_NONET) || $xml->doctype !== null) return null;
        $root = pmssRutorrentRpcShape($xml, ['methodCall'])[0];
        $parts = pmssRutorrentRpcChildren($root);
        if (count($parts) === 1) $parts = pmssRutorrentRpcShape($root, ['methodName']);
        else $parts = pmssRutorrentRpcShape($root, ['methodName', 'params']);
        $method = pmssRutorrentRpcText($parts[0]);
        $params = [];
        if (isset($parts[1])) {
            foreach (pmssRutorrentRpcChildren($parts[1]) as $param) {
                if ($param->nodeName !== 'param') return null;
                $params[] = pmssRutorrentRpcValue(pmssRutorrentRpcShape($param, ['value'])[0]);
            }
        }
        if (!pmssRutorrentRpcCallAllowed($method, $params, $home)) return null;
        $data = '';
        foreach ($params as $value) $data .= '<param>'.pmssRutorrentRpcValueXml($value).'</param>';
        return '<?xml version="1.0"?><methodCall><methodName>'.htmlspecialchars($method, ENT_XML1, 'UTF-8').'</methodName><params>'.$data.'</params></methodCall>';
    } catch (Throwable $error) {
        return null;
    } finally {
        libxml_clear_errors();
        if (PHP_VERSION_ID < 80000) libxml_disable_entity_loader($entities);
        libxml_use_internal_errors($previous);
    }
}
