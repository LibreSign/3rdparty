<?php

declare (strict_types=1);
namespace OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\Contract;

use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\ClientCertificateDto;
/** @internal */
interface ClientCertificateHttpClientInterface extends HttpClientInterface
{
    /**
     * A client that presents this certificate in the requests it makes. The current one is not changed.
     */
    public function withClientCertificate(ClientCertificateDto $certificate) : self;
}
