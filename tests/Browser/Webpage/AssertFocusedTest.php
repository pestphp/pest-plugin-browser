<?php

declare(strict_types=1);

use PHPUnit\Framework\ExpectationFailedException;

it('assert an element is focused', function (): void {
    Route::get('/', fn (): string => <<<'HTML'
    <div>
        <input type="text" name="firstname" id="firstname" data-test="firstname" autofocus />
        <input type="text" name="lastname" id="lastname" data-test="lastname" />
    </div>
    HTML);

    $page = visit('/');

    $page->assertFocused('@firstname');
    $page->assertNotFocused('@lastname');
});

it('may fail when asserting an element is focused but it is not', function (): void {
    Route::get('/', fn (): string => <<<'HTML'
    <div>
        <input type="text" name="firstname" id="firstname" data-test="firstname" autofocus />
        <input type="text" name="lastname" id="lastname" data-test="lastname" />
    </div>
    HTML);

    $page = visit('/');

    $page->assertFocused('@lastname');
})->throws(ExpectationFailedException::class);

it('may fail when asserting an element is not focused but it is', function (): void {
    Route::get('/', fn (): string => <<<'HTML'
    <div>
        <input type="text" name="firstname" id="firstname" data-test="firstname" autofocus />
    </div>
    HTML);

    $page = visit('/');

    $page->assertNotFocused('@firstname');
})->throws(ExpectationFailedException::class);

it('assert an element selected by text is focused', function (): void {
    Route::get('/', fn (): string => <<<'HTML'
    <div>
        <button type="button" autofocus>Save changes</button>
        <button type="button">Cancel</button>
    </div>
    HTML);

    $page = visit('/');

    $page->assertFocused('Save changes');
    $page->assertNotFocused('Cancel');
});

it('assert an element in an open shadow root is focused', function (): void {
    Route::get('/', fn (): string => <<<'HTML'
    <div id="host">
        <template shadowrootmode="open">
            <button type="button" data-test="save">Save changes</button>
            <button type="button" data-test="cancel">Cancel</button>
        </template>
    </div>
    <script>
        document.getElementById('host').shadowRoot.querySelector('button').focus();
    </script>
    HTML);

    $page = visit('/');

    $page->assertFocused('@save');
    $page->assertNotFocused('@cancel');
});

it('may fail when asserting an element in an open shadow root is not focused but it is', function (): void {
    Route::get('/', fn (): string => <<<'HTML'
    <div id="host">
        <template shadowrootmode="open">
            <button type="button" data-test="save">Save changes</button>
            <button type="button" data-test="cancel">Cancel</button>
        </template>
    </div>
    <script>
        document.getElementById('host').shadowRoot.querySelector('button').focus();
    </script>
    HTML);

    $page = visit('/');

    $page->assertNotFocused('@save');
})->throws(ExpectationFailedException::class);
