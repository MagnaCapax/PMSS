<?php
namespace PMSS\Tests;

/**
 * Runs shipped browser code in node, with small stand-ins for the page, and returns what the code did (the calls it
 * made, the text it wrote). The Debian 11 test machine has no node; there the test is skipped, in plain words.
 * Needs the TestCase helpers of the class that uses it.
 */
trait NodeBrowserTrait
{
    /** The node binary of this machine; a visible skip when there is none. */
    protected function pmssNodeOrSkip(): string
    {
        foreach (['/usr/bin/node', '/usr/local/bin/node', '/usr/bin/nodejs'] as $candidate) {
            if (is_executable($candidate)) return $candidate;
        }
        // A node installed by a setup step sits on the PATH only.
        $onPath = trim((string) @shell_exec('command -v node 2>/dev/null'));
        if ($onPath !== '' && is_executable($onPath)) return $onPath;
        throw new SkipTest('node is not installed on this machine, so the browser code is not run here');
    }

    /**
     * Run a JavaScript file in node and return the JSON array its last output line holds.
     *
     * @return array<mixed>
     */
    protected function pmssNodeRunJson(string $script): array
    {
        $node = $this->pmssNodeOrSkip();
        $file = $this->pmssWriteFile($this->pmssMakeTempDir('pmss-node-').'/run.js', $script);
        $run = $this->pmssExecArgvCommand([$node, $file], [], '2>&1');
        $this->assertSame(0, $run['rc'], $run['output']);
        $lines = $run['lines'];
        return $this->pmssDecodeJsonArray((string) end($lines), $run['output']);
    }

    /**
     * A page stand-in for scripts that talk to jQuery: `$` returns an object that accepts any call and writes
     * "$(selector).method(arguments)" to `events`; `$.Deferred`, `$.extend`, `$.each` work as in jQuery and `$.ajax`
     * writes its options to `ajaxCalls`. A selector put in `$.special` answers with the object that function returns.
     * The text is put in front of the browser code.
     */
    protected function pmssNodeJqueryStandIn(): string
    {
        return <<<'JS'
'use strict';
const vm = require('vm');
const events = [];
const ajaxCalls = [];
function show(value) {
    if (typeof value === 'function') return 'fn';
    if (value !== null && typeof value === 'object') return JSON.stringify(value);
    return String(value);
}
function recorder(name) {
    return new Proxy(function () {}, {
        get: function (target, key) {
            if (key === 'length') return 0;
            if (key === 'toString' || key === 'valueOf') return function () { return name; };
            if (typeof key === 'symbol' || key === 'then') return undefined;
            return function () {
                events.push(name + '.' + String(key) + '(' + [].slice.call(arguments).map(show).join(',') + ')');
                return recorder(name);
            };
        },
        apply: function () { return recorder(name); }
    });
}
function $(selector) {
    if (typeof selector === 'string' && $.special[selector]) return $.special[selector]();
    if (typeof selector === 'function') return recorder('$(fn)');
    return recorder('$(' + (typeof selector === 'object' ? 'object' : selector) + ')');
}
$.special = {};
$.Deferred = function () {
    let state = 'pending';
    let values = [];
    const done = [];
    const fail = [];
    const deferred = {
        resolve: function () { if (state === 'pending') { state = 'resolved'; values = [].slice.call(arguments); done.forEach(function (f) { f.apply(null, values); }); } return deferred; },
        reject: function () { if (state === 'pending') { state = 'rejected'; values = [].slice.call(arguments); fail.forEach(function (f) { f.apply(null, values); }); } return deferred; },
        done: function (f) { if (state === 'resolved') f.apply(null, values); else done.push(f); return deferred; },
        fail: function (f) { if (state === 'rejected') f.apply(null, values); else fail.push(f); return deferred; },
        promise: function () { return deferred; }
    };
    return deferred;
};
$.extend = function (target) { for (let i = 1; i < arguments.length; i++) Object.assign(target, arguments[i]); return target; };
$.each = function (data, callback) { Object.keys(data).forEach(function (key) { callback(key, data[key]); }); };
$.ajax = function (request) { ajaxCalls.push(request); };
JS;
    }

    /** The source of one named JavaScript function out of a page or script, with its braces matched (strings and comments skipped). */
    protected function pmssJsFunctionSource(string $source, string $name): string
    {
        $start = strpos($source, 'function '.$name.'(');
        $this->assertTrue($start !== false, 'function '.$name.' not found in the script');
        $depth = 0;
        $length = strlen($source);
        for ($i = (int) strpos($source, '{', (int) $start); $i < $length; ++$i) {
            $char = $source[$i];
            if ($char === '"' || $char === "'") {
                for (++$i; $i < $length && $source[$i] !== $char; ++$i) {
                    if ($source[$i] === '\\') ++$i;
                }
            } elseif ($char === '/' && ($source[$i + 1] ?? '') === '/') {
                $i = (int) strpos($source, "\n", $i);
            } elseif ($char === '/' && ($source[$i + 1] ?? '') === '*') {
                $i = (int) strpos($source, '*/', $i) + 1;
            } elseif ($char === '{') {
                ++$depth;
            } elseif ($char === '}' && --$depth === 0) {
                return substr($source, (int) $start, $i - (int) $start + 1);
            }
        }
        $this->fail('function '.$name.' has no closing brace');
        return '';
    }
}
