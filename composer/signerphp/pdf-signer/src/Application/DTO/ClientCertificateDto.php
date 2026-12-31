<?php

declare (strict_types=1);
namespace OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO;

/**
 * PKCS#12 archive that identifies the client to a server that asks for a certificate (mutual TLS).
 */
final readonly class ClientCertificateDto
{
    public function __construct(
        #[\SensitiveParameter]
        public string $pkcs12,
        #[\SensitiveParameter]
        public string $password
    )
    {
    }
}
