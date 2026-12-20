<?php

declare(strict_types=1);

namespace Pest\Browser\Support;

use Pest\Browser\Playwright\Element;
use Pest\Browser\Playwright\Locator;
use Pest\Browser\Playwright\Page;
use PHPUnit\Framework\ExpectationFailedException;

/**
 * @internal
 */
final readonly class GuessLocator
{
    /**
     * Creates a new guess locator instance.
     */
    public function __construct(
        private Page $page,
    ) {
        //
    }

    /**
     * Guesses the locator for the given page and selector.
     */
    public function for(string $selector, ?string $value = null): Locator
    {
        $cssSelector = null;

        if (Selector::isExplicit($selector)) {
            $cssSelector = $selector;

            if ($value !== null) {
                $cssSelector .= sprintf('[value=%s]', Selector::escapeForAttributeSelectorOrRegex($value, true));
            }

            $locator = $this->page->locator($cssSelector);

            if (Selector::startsLikeSelector($selector)) {
                return $locator;
            }

            // Text, ids and names such as "Email *", "form.name" or "test.com" look like CSS too, so the
            // selector is used as CSS when it matches, and is otherwise also tried as an id, name or text.
            try {
                if ($locator->first()->elementHandle() instanceof Element) {
                    return $locator;
                }
            } catch (ExpectationFailedException) {
                // Not valid CSS, such as "Email:" or "Price (USD)"
                $cssSelector = null;
            }
        }

        if (Selector::isDataTest($selector)) {
            $id = Selector::escapeForAttributeSelectorOrRegex(str_replace('@', '', $selector), true);

            if ($value !== null) {
                $value = sprintf('[value=%s]', Selector::escapeForAttributeSelectorOrRegex($value, true));

                return $this->page->unstrict(
                    fn (): Locator => $this->page->locator(
                        "[data-testid=$id]$value, [data-test=$id]$value",
                    ),
                );
            }

            return $this->page->unstrict(
                fn (): Locator => $this->page->locator(
                    "[data-testid=$id], [data-test=$id]",
                ),
            );
        }

        foreach (['[id=%s]', '[name=%s]'] as $format) {
            $formattedSelector = sprintf($format, Selector::escapeForAttributeSelectorOrRegex($selector, true));

            if ($value !== null) {
                $formattedSelector .= sprintf('[value=%s]', Selector::escapeForAttributeSelectorOrRegex($value, true));
            }

            $locator = $this->page->unstrict(
                fn (): Locator => $this->page->locator($formattedSelector),
            );

            if ($locator->count() > 0) {
                return $locator;
            }
        }

        if ($cssSelector !== null) {
            if ($value !== null) {
                return $this->page->locator($cssSelector);
            }

            // Nothing matches yet, so wait for an element that matches the selector as CSS or as text
            $cssOrTextSelector = sprintf(
                '%s >> internal:or=%s',
                $cssSelector,
                json_encode(Selector::getByTextSelector($selector, true), JSON_THROW_ON_ERROR),
            );

            return $this->page->unstrict(
                fn (): Locator => $this->page->locator($cssOrTextSelector),
            );
        }

        if ($value !== null) {
            return throw new ExpectationFailedException(
                sprintf('Selector [%s] does not match any element.', $selector)
            );
        }

        return $this->page->unstrict(
            fn (): Locator => $this->page->getByText($selector, true),
        );
    }
}
