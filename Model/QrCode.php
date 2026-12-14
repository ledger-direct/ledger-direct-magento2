<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Model;

use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

/**
 * A QR code drawn on the server, as an SVG data URI for an img element
 *
 * One building block for every code the module shows without JavaScript: the payment page's
 * request (LD-0037) and, in the admin's order view, a refund's request and its destination and tag
 * each by itself. What a code encodes is the caller's; nothing here builds or changes it.
 */
class QrCode
{
    /**
     * The SVG's edge in pixels; the page scales it
     */
    private const SIZE = 320;

    /**
     * The quiet zone around the code, in modules
     */
    private const MARGIN = 1;

    /**
     * The code of a text as a data URI
     *
     * @param string $text
     * @return string
     */
    public function dataUri(string $text): string
    {
        $writer = new Writer(new ImageRenderer(new RendererStyle(self::SIZE, self::MARGIN), new SvgImageBackEnd()));

        return 'data:image/svg+xml;base64,' . base64_encode($writer->writeString($text));
    }
}
