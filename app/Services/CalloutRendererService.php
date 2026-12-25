<?php

declare(strict_types=1);

namespace App\Services;

use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use League\CommonMark\Util\HtmlElement;
use League\CommonMark\Util\Xml;

/** Renders a quote marked as a callout. Returning null leaves every other quote to the default renderer. */
final class CalloutRendererService implements NodeRendererInterface
{
    /** Node data key holding what `ObsidianSyntaxParser::detachCallout` returned. */
    public const string DATA_KEY = 'callout';

    private const array TONES = [
        'tip' => 'success', 'hint' => 'success', 'success' => 'success', 'check' => 'success', 'done' => 'success',
        'warning' => 'warning', 'caution' => 'warning', 'attention' => 'warning', 'important' => 'warning',
        'question' => 'warning', 'help' => 'warning', 'faq' => 'warning',
        'danger' => 'destructive', 'error' => 'destructive', 'bug' => 'destructive',
        'failure' => 'destructive', 'fail' => 'destructive', 'missing' => 'destructive',
        'example' => 'neutral', 'quote' => 'neutral', 'cite' => 'neutral',
    ];

    public function render(Node $node, ChildNodeRendererInterface $childRenderer): ?HtmlElement
    {
        $callout = $node->data->get(self::DATA_KEY, null);
        if (! is_array($callout)) {
            return null;
        }

        ['kind' => $kind, 'title' => $title, 'fold' => $fold] = $callout;
        // The kind is always written out, so the colour is never the only sign of it.
        $heading = '<strong>'.Xml::escape(mb_ucfirst(strtr($kind, '-_', '  '))).'</strong>'.($title === null ? '' : ' '.Xml::escape($title));
        $attributes = ['data-callout' => self::TONES[$kind] ?? 'info'];
        $body = "\n".$childRenderer->renderNodes($node->children())."\n";

        if ($fold !== null) {
            return new HtmlElement('details', $attributes + ($fold === 'open' ? ['open' => true] : []), new HtmlElement('summary', [], $heading).$body);
        }

        return new HtmlElement('div', $attributes + ['role' => 'note'], new HtmlElement('p', [], $heading).$body);
    }
}
