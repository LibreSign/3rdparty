<?php

declare (strict_types=1);
namespace OCA\Libresign\Vendor\SignerPHP\PdfSigner\Domain\Exception;

/**
 * Why a certificate or PKCS#12 archive was rejected, so callers do not have to parse
 * OpenSSL messages, which change between versions.
 * @internal
 */
enum InvalidCertificateReason : string
{
    /** The reason was not classified. */
    case Unknown = 'unknown';
    /** The file is missing, unreadable, or is not a PKCS#12 archive. */
    case Unreadable = 'unreadable';
    /** The MAC does not match, or the password does not decrypt the archive. */
    case WrongPassword = 'wrong_password';
    /** The archive uses a legacy cipher and allowLegacyPkcs12 is off. */
    case LegacyPkcs12Disabled = 'legacy_pkcs12_disabled';
    /** The archive uses a legacy cipher outside the supported compatibility profile. */
    case UnsupportedLegacyPkcs12 = 'unsupported_legacy_pkcs12';
    /** The archive does not hold both a certificate and its private key. */
    case MissingCertificateOrKey = 'missing_certificate_or_key';
    /** The certificate metadata cannot be parsed. */
    case InvalidCertificate = 'invalid_certificate';
    /** The certificate has expired. */
    case Expired = 'expired';
    /** Re-exporting the archive with modern encryption failed. */
    case ExportFailed = 'export_failed';
}
