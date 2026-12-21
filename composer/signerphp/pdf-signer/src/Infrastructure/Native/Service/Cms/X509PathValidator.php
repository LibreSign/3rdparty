<?php

declare (strict_types=1);
namespace OCA\Libresign\Vendor\SignerPHP\PdfSigner\Infrastructure\Native\Service\Cms;

/**
 * Native X.509 certification path validation for a signer certificate. This is a subset of
 * RFC 5280 / `X509_verify_cert()`, not a full replacement for it:
 *
 * - builds leaf -> trust anchor from the supplied intermediates (any order, irrelevant ones ignored);
 * - checks every signature, validity period at the reference time, CA basicConstraints/pathLen and
 *   keyCertSign usage, and rejects MD5/SHA-1 signatures (RSASSA-PSS included) and keys under
 *   80 bits of security (OpenSSL's default security level);
 * - fails closed on what it does not enforce: unknown critical extensions, and nameConstraints,
 *   policyMappings, policyConstraints or inhibitAnyPolicy anywhere in the path;
 * - any certificate of the trust store can be the anchor (no self-signed root required).
 *
 * Not done here: revocation, policy processing with a required explicit policy, and purpose
 * (extKeyUsage) checks, which callers make for their own purpose. Error messages follow
 * OpenSSL's wording ("certificate has expired", ...).
 * @internal
 */
final readonly class X509PathValidator
{
    public const MAX_PATH_LENGTH = 10;
    /**
     * Upper bound on the issuer signatures checked by one validate() call: a bundle of many
     * certificates sharing a subject name cannot make the depth-first search do unbounded work.
     */
    public const MAX_SIGNATURE_CHECKS = 256;
    private const NO_ISSUER = 'unable to get local issuer certificate';
    public function __construct(private int $maxPathLength = self::MAX_PATH_LENGTH, private int $maxSignatureChecks = self::MAX_SIGNATURE_CHECKS)
    {
    }
    /**
     * @param  array<array-key, string>  $untrustedDer  intermediates offered by the signature
     * @param  array<array-key, string>  $trustedDer  trust anchors
     * @return string|null null when a valid path exists, otherwise the reason it does not
     */
    public function validate(string $leafDer, array $untrustedDer, array $trustedDer, \DateTimeImmutable $validationTime) : ?string
    {
        $leaf = X509PathCertificate::fromDer($leafDer);
        if ($leaf === null) {
            return 'Could not decode signer certificate from CMS payload.';
        }
        $trusted = self::decodeAll($trustedDer);
        if ($trusted === []) {
            return 'Trust store does not contain any readable certificate.';
        }
        $untrusted = self::decodeAll($untrustedDer);
        $time = $validationTime->getTimestamp();
        $problem = $this->certificateProblem($leaf, $time) ?? ($leaf->hasWeakPublicKey() ? 'EE certificate key too weak' : null);
        if ($problem !== null) {
            return self::describe($problem, 0, $leaf);
        }
        // A signer certificate pinned in the trust store. The trust store copy must itself be valid at
        // the reference time: matching is by subject and key, so an expired pinned copy must not vouch
        // for a newly issued certificate with the same key. Other anchors (such as a valid renewal) are
        // still tried, and otherwise the issuer search below decides.
        foreach ($trusted as $anchor) {
            if ($anchor->hasSameIdentityAs($leaf) && $this->certificateProblem($anchor, $time) === null) {
                return null;
            }
        }
        /** @var list<array{0:string,1:int,2:X509PathCertificate}> $errors */
        $errors = [];
        $signatureChecks = 0;
        if ($this->extend([$leaf], $trusted, $untrusted, $time, $errors, $signatureChecks)) {
            return null;
        }
        if ($signatureChecks > $this->maxSignatureChecks) {
            return self::describe(self::NO_ISSUER . ' (too many candidate issuers)', 0, $leaf);
        }
        [$message, $depth, $certificate] = $errors[0] ?? [self::NO_ISSUER, 0, $leaf];
        return self::describe($message, $depth, $certificate);
    }
    /**
     * Certificates of a PEM trust bundle (OpenSSL CAfile format), or of a single DER file, as DER.
     * OpenSSL `TRUSTED CERTIFICATE` blocks are skipped: their auxiliary trust/reject settings are
     * not interpreted, and dropping them would trust a certificate the store may restrict.
     *
     * @return list<string>
     */
    public static function certificatesFromBundle(string $contents) : array
    {
        if (\preg_match_all('/-----BEGIN (?:X509 )?CERTIFICATE-----(.*?)-----END (?:X509 )?CERTIFICATE-----/s', $contents, $matches) < 1) {
            return \str_starts_with($contents, "0") ? [$contents] : [];
        }
        $certificates = [];
        foreach ($matches[1] as $body) {
            $der = \base64_decode((string) \preg_replace('/\\s+/', '', $body), \true);
            if ($der === \false || $der === '') {
                continue;
            }
            $certificates[] = $der;
        }
        return $certificates;
    }
    /**
     * Depth-first search for an issuer chain from the last certificate of $path to a trust anchor,
     * trying trust-store issuers first. Rejected candidates are recorded in $errors (first one wins).
     * The search stops once more than maxSignatureChecks signatures have been checked.
     *
     * @param  non-empty-list<X509PathCertificate>  $path
     * @param  list<X509PathCertificate>  $trusted
     * @param  list<X509PathCertificate>  $untrusted
     * @param  list<array{0:string,1:int,2:X509PathCertificate}>  $errors
     */
    private function extend(array $path, array $trusted, array $untrusted, int $time, array &$errors, int &$signatureChecks) : bool
    {
        $depth = \count($path) - 1;
        $current = $path[$depth];
        $candidates = $this->issuerCandidates($current, $path, $trusted, $untrusted);
        if ($candidates === []) {
            $message = !$current->isSelfIssued() ? self::NO_ISSUER : ($depth === 0 ? 'self-signed certificate' : 'self-signed certificate in certificate chain');
            $errors[] = [$message, $depth, $current];
            return \false;
        }
        foreach ($candidates as [$issuer, $isAnchor]) {
            if (++$signatureChecks > $this->maxSignatureChecks) {
                return \false;
            }
            if (\openssl_x509_verify($current->pem, $issuer->pem) !== 1) {
                $errors[] = ['certificate signature failure', $depth, $current];
                continue;
            }
            if ($current->hasWeakSignatureAlgorithm()) {
                $errors[] = ['CA signature digest algorithm too weak', $depth, $current];
                continue;
            }
            $problem = $this->issuerProblem($issuer, $path) ?? $this->certificateProblem($issuer, $time);
            if ($problem !== null) {
                $errors[] = [$problem, $depth + 1, $issuer];
                continue;
            }
            if ($isAnchor) {
                return \true;
            }
            if ($depth + 2 >= $this->maxPathLength) {
                $errors[] = ['certificate chain too long', $depth + 1, $issuer];
                continue;
            }
            if ($this->extend([...$path, $issuer], $trusted, $untrusted, $time, $errors, $signatureChecks)) {
                return \true;
            }
        }
        return \false;
    }
    /**
     * Possible issuers of $certificate: subject matches its issuer name (byte-equal or after
     * canonicalization, as OpenSSL compares names) and, when both sides carry
     * key identifiers, SKI equals its AKI. Certificates whose subject and key are already on the
     * path are skipped (no loops), as are exact duplicates. Other certificates sharing a subject
     * and key, such as an expired intermediate and its renewal, stay separate candidates so the
     * search can fall back to the next one, even when the expired copy is a trust anchor; trust
     * anchors are still tried first. maxSignatureChecks bounds that search.
     *
     * @param  list<X509PathCertificate>  $path
     * @param  list<X509PathCertificate>  $trusted
     * @param  list<X509PathCertificate>  $untrusted
     * @return list<array{0:X509PathCertificate,1:bool}> candidate, is trust anchor
     */
    private function issuerCandidates(X509PathCertificate $certificate, array $path, array $trusted, array $untrusted) : array
    {
        $candidates = [];
        foreach ([[$trusted, \true], [$untrusted, \false]] as [$pool, $isAnchor]) {
            foreach ($pool as $issuer) {
                if (!$certificate->hasIssuerName($issuer) || $certificate->authorityKeyIdentifier !== null && $issuer->subjectKeyIdentifier !== null && $certificate->authorityKeyIdentifier !== $issuer->subjectKeyIdentifier) {
                    continue;
                }
                foreach ($path as $known) {
                    if ($known->hasSameIdentityAs($issuer)) {
                        continue 2;
                    }
                }
                foreach ($candidates as [$known]) {
                    if ($known->der === $issuer->der) {
                        continue 2;
                    }
                }
                $candidates[] = [$issuer, $isAnchor];
            }
        }
        return $candidates;
    }
    /**
     * CA checks for a certificate used to sign the last certificate of $path.
     *
     * @param  non-empty-list<X509PathCertificate>  $path
     */
    private function issuerProblem(X509PathCertificate $issuer, array $path) : ?string
    {
        // As OpenSSL: without basicConstraints, only a v1 self-signed root or a keyCertSign key usage makes a CA.
        $isCa = $issuer->isCa ?? $issuer->version === 1 && $issuer->isSelfIssued() || $issuer->keyCertSign === \true;
        if (!$isCa) {
            return 'invalid CA certificate';
        }
        if ($issuer->hasWeakPublicKey()) {
            return 'CA certificate key too weak';
        }
        if ($issuer->keyCertSign === \false) {
            return 'key usage does not include certificate signing';
        }
        if ($issuer->pathLength !== null) {
            $intermediates = 0;
            foreach (\array_slice($path, 1) as $certificate) {
                $intermediates += $certificate->isSelfIssued() ? 0 : 1;
            }
            if ($intermediates > $issuer->pathLength) {
                return 'path length constraint exceeded';
            }
        }
        return null;
    }
    private function certificateProblem(X509PathCertificate $certificate, int $time) : ?string
    {
        if ($time < $certificate->notBefore) {
            return 'certificate is not yet valid';
        }
        if ($time > $certificate->notAfter) {
            return 'certificate has expired';
        }
        if ($certificate->unrecognizedCriticalExtensions !== []) {
            return 'unhandled critical extension';
        }
        if ($certificate->unsupportedConstraints !== []) {
            return 'unsupported ' . \implode(', ', $certificate->unsupportedConstraints) . ' extension';
        }
        return null;
    }
    /**
     * @param  array<array-key, string>  $certificatesDer
     * @return list<X509PathCertificate>
     */
    private static function decodeAll(array $certificatesDer) : array
    {
        $certificates = [];
        foreach ($certificatesDer as $der) {
            $certificate = X509PathCertificate::fromDer($der);
            if ($certificate !== null) {
                $certificates[] = $certificate;
            }
        }
        return $certificates;
    }
    private static function describe(string $message, int $depth, X509PathCertificate $certificate) : string
    {
        return \sprintf('%s (depth %d: %s)', $message, $depth, $certificate->subjectName());
    }
}
