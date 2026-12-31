<?php

declare (strict_types=1);
namespace OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO;

use InvalidArgumentException;
/** @internal */
final readonly class TimestampOptionsDto
{
    public HashAlgorithm $hashAlgorithm;
    /**
     * @var array<string, string>
     */
    public array $customHeaders;
    public function __construct(
        public string $tsaUrl,
        HashAlgorithm|string $hashAlgorithm = HashAlgorithm::Sha256,
        public bool $certReq = \true,
        public ?string $username = null,
        public ?string $password = null,
        public int $timeoutSeconds = 15,
        public ?string $oauthClientId = null,
        public ?string $oauthClientSecret = null,
        public ?string $oauthTokenUrl = null,
        array $customHeaders = [],
        /** Policy the TSA must apply (reqPolicy of RFC 3161), in dotted notation; null leaves it to the TSA. */
        public ?string $policyOid = null,
        public ?ClientCertificateDto $clientCertificate = null
    )
    {
        if ($policyOid !== null && \preg_match('/\\A(?:[01]\\.(?:[0-9]|[1-3][0-9])|2\\.(?:0|[1-9][0-9]*))(?:\\.(?:0|[1-9][0-9]*))*\\z/', $policyOid) !== 1) {
            throw new InvalidArgumentException('Invalid TSA policy OID: ' . $policyOid);
        }
        $this->hashAlgorithm = HashAlgorithm::fromString($hashAlgorithm);
        $this->customHeaders = $this->normalizeCustomHeaders($customHeaders);
    }
    /**
     * @param  array<mixed>  $customHeaders
     * @return array<string, string>
     */
    private function normalizeCustomHeaders(array $customHeaders) : array
    {
        $normalized = [];
        foreach ($customHeaders as $name => $value) {
            if (!\is_string($name) || \trim($name) === '' || !\is_string($value)) {
                continue;
            }
            $normalized[$this->canonicalizeHeaderName($name)] = $value;
        }
        return $normalized;
    }
    private function canonicalizeHeaderName(string $name) : string
    {
        $parts = \explode('-', \str_replace('_', '-', \strtolower(\trim($name))));
        $parts = \array_map(static fn(string $part): string => \ucfirst($part), $parts);
        return \implode('-', $parts);
    }
}
