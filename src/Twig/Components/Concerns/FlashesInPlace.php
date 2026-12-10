<?php

declare(strict_types=1);

namespace App\Twig\Components\Concerns;

/**
 * A success notice from a LiveAction. Its response only re-renders the component's fragment, not the layout, so a plain addFlash()
 * would not show until the next full navigation: a browser event lets the layout's JS show it at once.
 */
trait FlashesInPlace
{
    private function flashSuccess(string $message): void
    {
        $this->dispatchBrowserEvent('flash:show', ['type' => 'success', 'message' => $message]);
    }
}
