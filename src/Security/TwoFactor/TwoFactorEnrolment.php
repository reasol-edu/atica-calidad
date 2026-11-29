<?php

declare(strict_types=1);

namespace App\Security\TwoFactor;

use App\Entity\Teacher;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use OTPHP\TOTP;
use Psr\Clock\ClockInterface;
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\Totp\TotpAuthenticatorInterface;

/**
 * Turning two-step verification on and off for a teacher. The secret is made here, shown as a QR code drawn here (an SVG: no
 * external QR service ever sees it) and as text, and only kept once the teacher proves the app has it with a first code. With it
 * come ten single-use recovery codes, shown once and kept only as hashes.
 */
final class TwoFactorEnrolment
{
    private const int BACKUP_CODES = 10;

    /** The same as the bundle's TOTP (config/packages/scheb_2fa.yaml): 6 digits every 30 s, SHA-1, 20 s of clock skew. */
    private const int LEEWAY = 20;

    public const string ISSUER = 'ÁTICA Calidad';

    public function __construct(
        private readonly TotpAuthenticatorInterface $totp,
        private readonly ClockInterface $clock,
    ) {}

    /** 160 bits, the size RFC 4226 recommends: 32 characters to type when the QR cannot be scanned (the bundle's own makes 52). */
    public function newSecret(): string
    {
        return \ParagonIE\ConstantTime\Base32::encodeUpperUnpadded(random_bytes(20));
    }

    /** The QR code of the secret for the authenticator app, as inline SVG. */
    public function qrCode(Teacher $teacher, string $secret): string
    {
        $writer = new Writer(new ImageRenderer(new RendererStyle(220, 1), new SvgImageBackEnd()));

        return $writer->writeString($this->provisioningUri($teacher, $secret));
    }

    /** Whether $code is the one the app shows now for $secret (one not yet saved: the one being set up). */
    public function verifyNew(string $secret, string $code): bool
    {
        $code = preg_replace('/\D/', '', $code) ?? '';
        $now  = max(0, $this->clock->now()->getTimestamp());

        return $code !== '' && $secret !== '' && TOTP::createFromSecret($secret)->verify($code, $now, self::LEEWAY);
    }

    /** Whether the teacher proves to have it now: a current code of the app, or one of their recovery codes (spent if so). */
    public function verifyCurrent(Teacher $teacher, string $code): bool
    {
        if ($teacher->isTotpAuthenticationEnabled() && $this->totp->checkCode($teacher, $code)) {
            return true;
        }
        if ($teacher->isBackupCode($code)) {
            $teacher->invalidateBackupCode($code);

            return true;
        }

        return false;
    }

    /**
     * Turns it on with the confirmed secret.
     *
     * @return list<string> the recovery codes, to show this once
     */
    public function enable(Teacher $teacher, string $secret): array
    {
        $codes = self::backupCodes();
        $teacher->enableTotp($secret, array_map(Teacher::backupCodeHash(...), $codes), $this->clock->now());

        return $codes;
    }

    /** @return list<string> a new set of recovery codes (the old ones stop working), to show this once */
    public function regenerateBackupCodes(Teacher $teacher): array
    {
        $codes = self::backupCodes();
        $teacher->replaceBackupCodes(array_map(Teacher::backupCodeHash(...), $codes));

        return $codes;
    }

    private function provisioningUri(Teacher $teacher, string $secret): string
    {
        if ($secret === '' || $teacher->getUsername() === '') {
            throw new \LogicException('A secret and a username are needed to set up two-step verification.');
        }
        $totp = TOTP::createFromSecret($secret);
        $totp->setLabel($teacher->getUsername());
        $totp->setIssuer(self::ISSUER);

        return $totp->getProvisioningUri();
    }

    /** @return list<string> «XXXX-XXXX», from an alphabet without 0/O nor 1/I/L */
    private static function backupCodes(): array
    {
        $alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
        $codes    = [];
        for ($i = 0; $i < self::BACKUP_CODES; ++$i) {
            $code = '';
            for ($c = 0; $c < 8; ++$c) {
                $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $codes[] = substr($code, 0, 4) . '-' . substr($code, 4);
        }

        return $codes;
    }
}
