<?php

declare(strict_types=1);

namespace Pest\Browser\Api;

use Closure;
use Pest\Browser\Exceptions\BrowserExpectationFailedException;
use Pest\Browser\Execution;
use Pest\Browser\Playwright\Page;
use Pest\Browser\Playwright\Playwright;
use Pest\Browser\Playwright\Tracing;
use Pest\Browser\ServerManager;
use Pest\Browser\Support\Step;
use PHPUnit\Framework\ExpectationFailedException;
use Throwable;

/**
 * @mixin Webpage
 */
final class AwaitableWebpage
{
    use Concerns\Extendable;

    /**
     * Creates a new awaitable webpage instance.
     *
     * @param  array<int, string>  $nonAwaitableMethods
     */
    public function __construct(
        private readonly Page $page,
        private readonly string $initialUrl,
        private readonly array $nonAwaitableMethods = [
            'assertScreenshotMatches',
            'assertNoAccessibilityIssues',
            // Retrying this action would append the value to what was already typed.
            'typeSlowly',
            // An attempt that times out after the page received the input would be
            // repeated: a second click closes the menu the first one opened, a second
            // "add row" adds two. Playwright already waits for the element itself.
            'click',
            'rightClick',
            'press',
            'pressAndWaitFor',
            'keys',
            'drag',
            'append',
            // Retrying would run the whole callback again, and with it every action
            // inside that already reached the page.
            'withKeyDown',
            // Same as withKeyDown: a retry runs the whole callback again, so a click
            // inside a frame that already reached the page would fire twice.
            'withinFrame',
            // submit() is a click on the form's submit button.
            'submit',
            // Retrying can start another load or traverse another history entry. Let
            // Playwright wait within a single navigation attempt.
            'navigate',
            'refresh',
            'back',
            'forward',
        ],
    ) {
        //
    }

    /**
     * Awaits for the given method to assert true or fail.
     *
     * @param  array<int, mixed>  $arguments
     */
    public function __call(string $name, array $arguments): mixed
    {
        if (self::hasExtend($name)) {
            $extend = self::$extends[$name]->bindTo($this, self::class);

            assert($extend instanceof Closure);

            // Not retried as a whole: the page calls inside the extend already wait on their
            // own, and a retry would repeat every action that already reached the page.
            $tracing = $this->page->context()->tracing();

            if ($tracing instanceof Tracing && $tracing->path() !== null) {
                $caller = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0];

                $result = $tracing->group(
                    Step::title($name, $arguments),
                    $caller['file'] ?? null,
                    $caller['line'] ?? null,
                    fn (): mixed => $extend(...$arguments),
                );
            } else {
                $result = $extend(...$arguments);
            }

            return $result === null && self::returnsNothing($extend) ? $this : $result;
        }

        $webpage = new Webpage($this->page, $this->initialUrl);

        $call = in_array($name, $this->nonAwaitableMethods, true) || Playwright::timeout() <= 1000
            // @phpstan-ignore-next-line
            ? fn (): mixed => $webpage->{$name}(...$arguments)
            : fn (): mixed => Execution::instance()->waitForExpectation(
                // @phpstan-ignore-next-line
                fn () => $webpage->{$name}(...$arguments),
            );

        try {
            $tracing = $this->page->context()->tracing();

            if ($tracing instanceof Tracing && $tracing->path() !== null) {
                $caller = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0];

                $result = $tracing->group(
                    Step::title($name, $arguments),
                    $caller['file'] ?? null,
                    $caller['line'] ?? null,
                    $call,
                );
            } else {
                $result = $call();
            }
        } catch (ExpectationFailedException $e) {
            // Count the failed check, as PHPUnit does, so the test is not also reported as risky.
            expect(true)->toBeTrue();

            ServerManager::instance()->http()->throwLastThrowableIfNeeded();

            try {
                $browserException = BrowserExpectationFailedException::from($this->page, $e);
            } catch (Throwable) {
                throw $e;
            }

            throw $browserException;
        }

        ServerManager::instance()->http()->throwLastThrowableIfNeeded();

        return $result === $webpage
            ? $this
            : $result;
    }

    /**
     * Return the page instance.
     */
    public function page(): Page
    {
        return $this->page;
    }
}
