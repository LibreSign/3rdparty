<?php

declare (strict_types=1);
namespace OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Legacy;

use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\Service\Cms\Asn1Node;
/** @internal */
final class Pkcs12ImportBudget
{
    public const MAX_ARCHIVE_BYTES = 262144;
    private int $remainingRounds = 1000000;
    /**
     * Reserve hash rounds before deriving a key, IV or MAC.
     * A SHA-1-derived 24-byte key consumes two blocks, for example.
     */
    public function reserve(?Asn1Node $iterations, int $blocks = 1) : int
    {
        $count = 1;
        if ($iterations !== null) {
            $bytes = $iterations->expectTag(Asn1Node::TAG_INTEGER)->content;
            if ($bytes === '' || \strlen($bytes) > 3 || (\ord($bytes[0]) & 0x80) !== 0) {
                throw new \UnexpectedValueException('Unsupported PKCS#12 iteration count.');
            }
            $count = (int) \hexdec(\bin2hex($bytes));
        }
        if ($count < 1 || $blocks < 1 || $count > \intdiv($this->remainingRounds, $blocks)) {
            throw new \UnexpectedValueException('PKCS#12 import work budget exceeded.');
        }
        $this->remainingRounds -= $count * $blocks;
        return $count;
    }
}
