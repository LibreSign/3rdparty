<?php

/**
 * SPDX-FileCopyrightText: 2025 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

use Isolated\Symfony\Component\Finder\Finder;

// based on Arthur Schiwon blogpost:
// https://arthur-schiwon.de/isolating-nextcloud-app-dependencies-php-scoper

return [
	'prefix' => 'OCA\\Libresign\\Vendor',
	'output-dir' => 'composer',
	'finders' => [
		Finder::create()->files()
			->exclude([
				'bamarni',
				'bin',
				'roave',
			])
			->in('vendor'),
	],
	'patchers' => [
		// PHP-Scoper keeps single-quoted strings as written in the original source, with single
		// or double backslashes. Escape every backslash, so that the patchers below only need
		// to look for the double-backslash form.
		static function (string $filePath, string $prefix, string $content): string {
			if (!preg_match('~(twig/twig|mpdf/mpdf|smalot/pdfparser|phpseclib/phpseclib)/.*\.php$~', $filePath)) {
				return $content;
			}
			$patched = '';
			foreach (\PhpToken::tokenize($content) as $token) {
				if ($token->is(T_CONSTANT_ENCAPSED_STRING) && $token->text[0] === "'") {
					$value = preg_replace("~\\\\([\\\\'])~", '$1', substr($token->text, 1, -1));
					$patched .= "'" . addcslashes($value, "\\'") . "'";
					continue;
				}
				$patched .= $token->text;
			}
			return $patched;
		},
		// PHP-Scoper takes MaxMind\Db for the classes of the maxminddb extension and leaves them
		// without the prefix, but the scoped library declares them with it.
		static function (string $filePath, string $prefix, string $content): string {
			if (!preg_match('~(geoip2/geoip2|maxmind-db/reader)/src/.*\.php$~', $filePath)) {
				return $content;
			}
			return preg_replace('~^use MaxMind\\\\Db\\\\~m', 'use ' . addcslashes($prefix, '\\') . '\\\\MaxMind\\\\Db\\\\', $content);
		},
		// patchers for twig
		static function (string $filePath, string $prefix, string $content): string {
			if (!str_contains($filePath, 'twig/twig') || !str_ends_with($filePath, '.php')) {
				return $content;
			}
			// PHP-Scoper cannot rewrite class names emitted as string literals by ModuleNode.
			if (str_ends_with($filePath, 'twig/src/Node/ModuleNode.php')) {
				$scopedTwig = str_replace('\\', '\\\\', $prefix) . '\\\\Twig\\\\';
				return str_replace(
					['"use Twig\\\\', 'Twig\\\\Runtime\\\\EscaperRuntime'],
					['"use ' . $scopedTwig, $scopedTwig . 'Runtime\\\\EscaperRuntime'],
					$content,
				);
			}
			// ignore files where functions are declared
			if (str_contains($filePath, 'twig/src/Resources/')) {
				return $content;
			}

			// Fix \Twig\ FQCN references inside PHP string literals that are emitted as raw code
			// into compiled templates (e.g. ->raw('...\Twig\Extension\CoreExtension::...')).
			// php-scoper scopes actual class references but cannot scope names inside strings.
			$content = str_replace(
				'\\\\Twig\\\\',
				'\\\\' . str_replace('\\', '\\\\', $prefix) . '\\\\Twig\\\\',
				$content
			);

			return $content;
		},
		// patchers for Mpdf
		static function (string $filePath, string $prefix, string $content): string {
			if (!str_contains($filePath, 'mpdf/mpdf') || !str_ends_with($filePath, '.php')) {
				return $content;
			}
			$searchReplacePairs = [
				'\\\\Mpdf\\\\' => '\\\\' . $prefix . '\\\\Mpdf\\\\',
				"'Mpdf\\\\" => "'" . $prefix . '\\\\Mpdf\\\\',
				"'\\\\Mpdf\\\\" => "'\\\\" . $prefix . '\\\\Mpdf\\\\',
				'@var \\\\Mpdf\\\\' => '@var \\\\' . $prefix . '\\\\Mpdf\\\\',
				'use Mpdf\\\\' => 'use ' . $prefix . '\\\\Mpdf\\\\',
				'namespace Mpdf\\\\' => 'namespace ' . $prefix . '\\\\Mpdf\\\\',
			];
			foreach ($searchReplacePairs as $search => $replace) {
				$content = str_replace($search, $replace, $content);
			}

			$file = basename($filePath);

			return match ($file) {
				'FpdiTrait.php' => str_replace('use \\setasign\\', "use \\$prefix\\setasign\\", $content),
				'Mpdf.php' => str_replace(["$prefix\\\\r\\\\n", "$prefix\\\\</t"], ['\\r\\n', '</t'], $content),
				'functions.php' => str_replace("namespace $prefix;", '', $content),
				'LoggerAwareInterface.php',
				'LoggerAwareTrait.php',
				'MpdfPsrLogAwareTrait.php',
				'PsrLogAwareTrait.php' => str_replace("\\$prefix\\Psr\\Log\\LoggerInterface", '\\Psr\\Log\\LoggerInterface', $content),
				default => $content,
			};
		},
		// patchers for pdfparser
		static function (string $filePath, string $prefix, string $content): string {
			if (!str_contains($filePath, 'smalot/pdfparser') || !str_ends_with($filePath, '.php')) {
				return $content;
			}
			$s_prefix = str_replace('\\', '\\\\', $prefix);
			$content = str_replace("'\\\\Smalot\\\\PdfParser", "'\\\\" . $s_prefix . '\\\\Smalot\\\\PdfParser', $content);
			return $content;
		},
		// patchers for phpseclib
		// phpseclib uses string-based class references for dynamic class loading
		// (factory patterns, plugin systems) that php-scoper cannot rewrite automatically.
		// php-scoper doubles backslashes in single-quoted strings during processing, so
		// patchers must match the POST-scoper form (double-backslash) not the original source.
		// Pattern 1: '\\phpseclib4\\Class\\...' post-scoper form of dynamic class name strings
		//   Appears in: EC curve lookup, BigInteger engine lookup, X509 callable arrays, EC format keys
		// Pattern 2: \\phpseclib4\\Common\\Functions\\Strings:: in eval code strings (SymmetricKey.php)
		static function (string $filePath, string $prefix, string $content): string {
			if ((!str_contains($filePath, 'phpseclib/phpseclib') && !str_contains($filePath, 'composer/autoload')) || !str_ends_with($filePath, '.php')) {
				return $content;
			}
			$s_prefix = str_replace('\\', '\\\\', $prefix);
			// Composer's generated autoload files also need the scoped phpseclib namespace.
			$content = str_replace("'phpseclib4\\\\'", "'" . $s_prefix . "\\\\phpseclib4\\\\'", $content);
			// Post-scoper pattern A: '\\phpseclib4\\ (apostrophe + double-backslash BEFORE phpseclib4)
			// Original source had '\phpseclib4\...; scoper doubled the single backslashes.
			// Covers EC.php, Engine.php, X509.php, EC/Formats/Keys/JWK|OpenSSH|XML.php
			$content = str_replace("'\\\\phpseclib4\\\\", "'\\\\" . $s_prefix . "\\\\phpseclib4\\\\", $content);
			// Post-scoper pattern B: 'phpseclib4\\ (apostrophe + phpseclib4 + double-backslash, no leading backslash)
			// Original source had 'phpseclib4\...; scoper doubled the backslashes.
			// Covers AsymmetricKey.php, Math/BigInteger.php, EC/Formats/Keys/Common.php
			$content = str_replace("'phpseclib4\\\\", "'" . $s_prefix . "\\\\phpseclib4\\\\", $content);
			// Post-scoper pattern C: \\phpseclib4\\Common\\Functions\\Strings:: in eval code strings
			// Covers SymmetricKey.php inline eval blocks
			$content = str_replace("\\\\phpseclib4\\\\Common\\\\Functions\\\\Strings::", "\\\\" . $s_prefix . "\\\\phpseclib4\\\\Common\\\\Functions\\\\Strings::", $content);
			return $content;
		},
	],
];
