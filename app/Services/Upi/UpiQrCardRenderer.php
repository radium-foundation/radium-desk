<?php

namespace App\Services\Upi;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;
use RuntimeException;
use Throwable;

/**
 * Server-side branded PNG QR card (no external HTTP). Uses GD + bacon/bacon-qr-code.
 */
final class UpiQrCardRenderer
{
    private const WIDTH = 600;

    private const HEIGHT = 760;

    private const QUIET_ZONE = 4;

    public function render(string $upiUri, string $amount, string $vpa, string $publicRef): string
    {
        $matrix = $this->matrix($upiUri);
        if ($matrix === null) {
            throw new RuntimeException('Could not encode UPI QR payload.');
        }

        if (! extension_loaded('gd')) {
            throw new RuntimeException('GD extension is required for UPI QR card rendering.');
        }

        $image = imagecreatetruecolor(self::WIDTH, self::HEIGHT);
        if ($image === false) {
            throw new RuntimeException('Could not allocate QR card image.');
        }

        $white = imagecolorallocate($image, 255, 255, 255);
        $border = imagecolorallocate($image, 226, 232, 240);
        $textDark = imagecolorallocate($image, 15, 23, 42);
        $textMuted = imagecolorallocate($image, 100, 116, 139);
        $black = imagecolorallocate($image, 0, 0, 0);

        imagefilledrectangle($image, 0, 0, self::WIDTH, self::HEIGHT, $white);
        imagerectangle($image, 1, 1, self::WIDTH - 2, self::HEIGHT - 2, $border);
        imagerectangle($image, 2, 2, self::WIDTH - 3, self::HEIGHT - 3, $border);

        $header = 'Radium · Phil Technologies';
        $this->drawCenteredString($image, 5, $header, 48, $textDark);
        $this->drawCenteredString($image, 5, 'Scan to pay via UPI', 78, $textMuted);

        $moduleCount = count($matrix);
        $quiet = self::QUIET_ZONE;
        $qrModules = $moduleCount - ($quiet * 2);
        $targetSize = 360;
        $scale = max(1, (int) floor($targetSize / max(1, $qrModules)));
        $originX = (int) ((self::WIDTH - ($qrModules * $scale)) / 2);
        $originY = 120;

        for ($y = $quiet; $y < $moduleCount - $quiet; $y++) {
            for ($x = $quiet; $x < $moduleCount - $quiet; $x++) {
                if (($matrix[$y][$x] ?? false) !== true) {
                    continue;
                }
                $px = $originX + (($x - $quiet) * $scale);
                $py = $originY + (($y - $quiet) * $scale);
                imagefilledrectangle($image, $px, $py, $px + $scale - 1, $py + $scale - 1, $black);
            }
        }

        $amountLabel = 'Rs '.number_format((float) $amount, 2, '.', '');
        $this->drawCenteredString($image, 5, $amountLabel, 520, $textDark);
        $this->drawCenteredString($image, 4, $vpa, 560, $textMuted);
        $this->drawCenteredString($image, 4, 'Ref: '.$publicRef, 600, $textMuted);

        ob_start();
        imagepng($image);
        imagedestroy($image);
        $png = ob_get_clean();

        if (! is_string($png) || $png === '') {
            throw new RuntimeException('PNG encoding failed.');
        }

        return $png;
    }

    /**
     * @return list<list<bool>>|null
     */
    private function matrix(string $payload): ?array
    {
        $payload = trim($payload);
        if ($payload === '') {
            return null;
        }

        try {
            $qrCode = Encoder::encode($payload, ErrorCorrectionLevel::M());
        } catch (Throwable) {
            return null;
        }

        $bytes = $qrCode->getMatrix();
        $width = $bytes->getWidth();
        $height = $bytes->getHeight();
        if ($width < 21 || $height < 21 || $width !== $height) {
            return null;
        }

        $quiet = self::QUIET_ZONE;
        $size = $width + ($quiet * 2);
        $matrix = [];
        for ($y = 0; $y < $size; $y++) {
            $row = [];
            for ($x = 0; $x < $size; $x++) {
                $innerX = $x - $quiet;
                $innerY = $y - $quiet;
                $row[] = $innerX >= 0 && $innerX < $width && $innerY >= 0 && $innerY < $height
                    && $bytes->get($innerX, $innerY) !== 0;
            }
            $matrix[] = $row;
        }

        return $matrix;
    }

    /** @param resource $image */
    private function drawCenteredString($image, int $font, string $text, int $baselineY, int $color): void
    {
        $fontPath = $this->fontPath();
        if (is_readable($fontPath)) {
            $size = $font === 5 ? 20 : 14;
            $box = imagettfbbox($size, 0, $fontPath, $text);
            if ($box !== false) {
                $textWidth = abs($box[2] - $box[0]);
                $x = (int) ((self::WIDTH - $textWidth) / 2);
                imagettftext($image, $size, 0, max(0, $x), $baselineY, $color, $fontPath, $text);

                return;
            }
        }

        $textWidth = imagefontwidth($font) * strlen($text);
        $x = (int) ((self::WIDTH - $textWidth) / 2);
        imagestring($image, $font, max(0, $x), $baselineY - 12, $text, $color);
    }

    private function fontPath(): string
    {
        $candidates = [
            '/System/Library/Fonts/Supplemental/Arial.ttf',
            '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',
            '/usr/share/fonts/dejavu/DejaVuSans.ttf',
        ];

        foreach ($candidates as $path) {
            if (is_readable($path)) {
                return $path;
            }
        }

        return $candidates[0];
    }
}
