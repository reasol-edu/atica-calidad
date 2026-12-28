<?php

declare(strict_types=1);

namespace App\Service;

use Mpdf\AssetFetcher;

/**
 * What mPDF asks for the pictures and style sheets that the HTML names: nothing, ever. It looks for them with regular expressions, even
 * inside plain text (`@import url(…)`), so something a person typed could make the server read its own files or call an address of
 * its network. Our PDFs carry their pictures inside the HTML (`data:`), which do not come through here.
 */
final class NoAssetFetcher extends AssetFetcher
{
    /** The parent's collaborators are what it fetches with: not needed. */
    public function __construct() {}

    public function fetchDataFromPath($path, $originalSrc = null): string
    {
        return '';
    }
}
