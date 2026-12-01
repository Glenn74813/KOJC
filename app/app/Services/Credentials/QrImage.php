<?php

namespace App\Services\Credentials;

use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QRGdImagePNG;
use chillerlan\QRCode\Output\QRMarkupSVG;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Picqer\Barcode\Renderers\PngRenderer;
use Picqer\Barcode\Types\TypeCode128;

class QrImage
{
    public static function pngDataUri(string $data, int $scale = 6): string
    {
        $options = new QROptions([
            'outputInterface' => QRGdImagePNG::class,
            'eccLevel' => EccLevel::M,
            'scale' => $scale,
            'quietzoneSize' => 4,
            'outputBase64' => true,
        ]);

        return (new QRCode($options))->render($data);
    }

    public static function svg(string $data): string
    {
        $options = new QROptions([
            'outputInterface' => QRMarkupSVG::class,
            'eccLevel' => EccLevel::M,
            'outputBase64' => false,
            'quietzoneSize' => 4,
        ]);

        return (new QRCode($options))->render($data);
    }

    public static function code128PngDataUri(string $data): string
    {
        $barcode = (new TypeCode128)->getBarcode($data);
        $png = (new PngRenderer)->render($barcode, $barcode->getWidth() * 2, 60);

        return 'data:image/png;base64,'.base64_encode($png);
    }
}
