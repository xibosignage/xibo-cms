<?php
/*
 * Xibo Digital Signage
 * Copyright (C) 2006-2026 Xibo Signage Ltd
 *
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published
 * by the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 *
 * This program is also available under a commercial licence from
 * Xibo Signage Ltd. See https://xibosignage.com/terms
 */
namespace Xibo\Helper;

use Phinx\Console\PhinxApplication;
use Phinx\Wrapper\TextWrapper;

/**
 * Class Environment
 * @package Xibo\Helper
 */
class Environment
{
    public static $XMDS_VERSION = '7';
    public static $XLF_VERSION = 4;
    public static $VERSION_REQUIRED = '8.1.0';
    public static $VERSION_UNSUPPORTED = '9.0';
    public static $PLAYER_SUPPORT = 300;

    /**
     * @var string no longer kept up to date, kept so custom modules that read it don't fail
     * @deprecated use getVersion() instead, this will be removed in a later release
     */
    public static $WEBSITE_VERSION_NAME = '4.5.6';

    /** @var null cache migration status for the whole request */
    private static $migrationStatus = null;

    /** @var string the git commit ref */
    private static $gitCommit = null;

    /** @var string|null the CMS version, cached for the whole request */
    private static $version = null;

    /**
     * Is there a migration pending?
     * @return bool
     */
    public static function migrationPending()
    {
        // Allow missing migrations in dev mode.
        if (self::isDevMode()) {
            return self::getMigrationStatus() > 2;
        } else {
            return self::getMigrationStatus() != 0;
        }
    }

    /**
     * Should the CMS refuse to run until the database migrations have run?
     * @return bool
     */
    public static function migrationBlocks(): bool
    {
        return self::migrationPending();
    }

    /**
     * Get Migration Status
     * @return int
     */
    private static function getMigrationStatus()
    {
        if (self::$migrationStatus === null) {
            // Use a Phinx text wrapper to work out what the current status is
            // make sure this does not output anything to our output buffer
            ob_start();
            $phinx = new TextWrapper(new PhinxApplication(), ['configuration' => PROJECT_ROOT . '/phinx.php']);
            $phinx->getStatus();

            self::$migrationStatus = $phinx->getExitCode();
            ob_end_clean();
        }

        return self::$migrationStatus;
    }

    /**
     * Get Git Commit
     * @return string
     */
    public static function getGitCommit()
    {
        if (self::$gitCommit === null) {
            if (isset($_SERVER['GIT_COMMIT']) && $_SERVER['GIT_COMMIT'] === 'dev') {
                $out = [];
                exec('cat /var/www/cms/.git/$(cat /var/www/cms/.git/HEAD | cut -d\' \' -f2)', $out);
                self::$gitCommit = $out[0] ?? null;
            } else {
                self::$gitCommit = $_SERVER['GIT_COMMIT'] ?? null;
            }

            if (self::$gitCommit === null && file_exists(PROJECT_ROOT . '/commit.sha')) {
                self::$gitCommit = trim(file_get_contents(PROJECT_ROOT . '/commit.sha'));
            }
        }

        return self::$gitCommit ?? 'unknown';
    }

    /**
     * Get the CMS version
     * Channel builds stamp their minted calendar version into PROJECT_ROOT/version
     * (see Dockerfile), which also travels with the release archive. Any other
     * build (dev, PR, CI, git checkout) has no such file and reports the checked
     * out git branch, or "dev" when that can't be read either.
     * @return string
     */
    public static function getVersion(): string
    {
        if (self::$version === null) {
            self::$version = self::readVersionFile(PROJECT_ROOT . '/version')
                ?? self::readGitHead(PROJECT_ROOT . '/.git')
                ?? 'dev';
        }

        return self::$version;
    }

    /**
     * Get the stamped release version, or "dev" when there isn't one
     * Unlike getVersion() this never reports the git branch, so it's safe to send outside the install.
     * @return string
     */
    public static function getReleaseVersion(): string
    {
        return self::readVersionFile(PROJECT_ROOT . '/version') ?? 'dev';
    }

    /**
     * Read a version file
     * @param string $path
     * @return string|null the version, or null if the file is missing or empty
     */
    public static function readVersionFile(string $path): ?string
    {
        $version = is_file($path) ? trim((string)file_get_contents($path)) : '';

        return $version !== '' ? $version : null;
    }

    /**
     * Read the checked out branch from a git folder's HEAD file, without calling git
     * A worktree's .git is a file, not a folder, and isn't read.
     * @param string $gitDir
     * @return string|null the branch, the short SHA when detached, or null if it can't be read
     */
    public static function readGitHead(string $gitDir): ?string
    {
        $path = $gitDir . '/HEAD';
        $head = is_dir($gitDir) && is_file($path) ? trim((string)file_get_contents($path)) : '';

        if (preg_match('#^ref: refs/heads/(.+)$#', $head, $matches)) {
            return $matches[1];
        }

        if (preg_match('/^[0-9a-f]{40,64}$/i', $head)) {
            return substr($head, 0, 7);
        }

        return null;
    }

    /**
     * Check FileSystem Permissions
     * @return bool
     */
    public static function checkSettingsFileSystemPermissions()
    {
        $settingsPath = PROJECT_ROOT . '/web/settings.php';
        return (file_exists($settingsPath)) ? is_writable($settingsPath) : is_writable(PROJECT_ROOT . '/web');
    }

    /**
     * Check FileSystem Permissions
     * @return bool
     */
    public static function checkCacheFileSystemPermissions()
    {
        return is_writable(PROJECT_ROOT . '/cache');
    }

    /**
     * Check PHP version is within the preset parameters
     * @return bool
     */
    public static function checkPHP()
    {
        return (version_compare(phpversion(), self::$VERSION_REQUIRED) != -1) && (version_compare(phpversion(), self::$VERSION_UNSUPPORTED) != 1);
    }

    /**
     * Check PHP has the PDO module installed (with MySQL driver)
     */
    public static function checkPDO()
    {
        return extension_loaded("pdo_mysql");
    }

    /**
     * Check PHP has the GetText module installed
     * @return bool
     */
    public static function checkGettext()
    {
        return extension_loaded("gettext");
    }

    /**
     * Check PHP has JSON module installed
     * @return bool
     */
    public static function checkJson()
    {
        return extension_loaded("json");
    }

    /**
     *
     * Check PHP has SOAP module installed
     * @return bool
     */
    public static function checkSoap()
    {
        return extension_loaded("soap");
    }

    /**
     * Check PHP has GD module installed
     * @return bool
     */
    public static function checkGd()
    {
        return extension_loaded("gd");
    }

    /**
     * Check PHP has the DOM XML functionality installed
     * @return bool
     */
    public static function checkDomXml()
    {
        return extension_loaded("dom");
    }

    /**
     * Check PHP has the DOM functionality installed
     * @return bool
     */
    public static function checkDom()
    {
        return class_exists("DOMDocument");
    }

    /**
     * Check PHP has session functionality installed
     * @return bool
     */
    public static function checkSession()
    {
        return extension_loaded("session");
    }

    /**
     * Check PHP has PCRE functionality installed
     * @return bool
     */
    public static function checkPCRE()
    {
        return extension_loaded("pcre");
    }

    /**
     * Check PHP has FileInfo functionality installed
     * @return bool
     */
    public static function checkFileInfo()
    {
        return extension_loaded("fileinfo");
    }

    public static function checkZip()
    {
        return extension_loaded('zip');
    }

    public static function checkIntlDateFormat()
    {
        return class_exists('IntlDateFormatter');
    }


    /**
     * Check to see if curl is installed
     */
    public static function checkCurlInstalled()
    {
        return function_exists('curl_version');
    }

    /**
     * Check PHP is setup for large file uploads
     * @return bool
     */
    public static function checkPHPUploads()
    {
        # Consider 0 - 128M warning / < 120 seconds
        # Variables to check:
        #    post_max_size
        #    upload_max_filesize
        #    max_execution_time

        $minSize = ByteFormatter::toBytes('128M');

        if (ByteFormatter::toBytes(ini_get('post_max_size')) < $minSize)
            return false;

        if (ByteFormatter::toBytes(ini_get('upload_max_filesize')) < $minSize)
            return false;

        if (ini_get('max_execution_time') < 120)
            return false;

        // All passed
        return true;
    }

    public static function getMaxUploadSize()
    {
        return ini_get('upload_max_filesize');
    }

    /**
     * Check open ssl is available
     * @return bool
     */
    public static function checkOpenSsl()
    {
        return extension_loaded('openssl');
    }

    /**
     * @inheritdoc
     * https://stackoverflow.com/a/45767760
     */
    public static function getMemoryLimitBytes()
    {
        return intval(str_replace(array('G', 'M', 'K'), array('000000000', '000000', '000'), ini_get('memory_limit')));
    }

    /**
     * @return bool
     */
    public static function checkTimezoneIdentifiers()
    {
        return function_exists('timezone_identifiers_list');
    }

    /**
     * @return bool
     */
    public static function checkAllowUrlFopen()
    {
        return ini_get('allow_url_fopen');
    }

    /**
     * @return bool
     */
    public static function checkCurl()
    {
        return extension_loaded('curl');
    }

    /**
     * @return bool
     */
    public static function checkSimpleXml()
    {
        return extension_loaded('simplexml');
    }

    /**
     * @param $url
     * @return bool
     */
    public static function checkUrl($url)
    {
        return (stripos($url, '/web/') === false);
    }

    /**
     * Is the CMS in DEV mode?
     * @return bool
     */
    public static function isDevMode()
    {
        return (isset($_SERVER['CMS_DEV_MODE']) && $_SERVER['CMS_DEV_MODE'] === 'true');
    }

    /**
     * Is debugging forced ON for this request?
     * @return bool
     */
    public static function isForceDebugging()
    {
        return (isset($_SERVER['CMS_FORCE_DEBUG']) && $_SERVER['CMS_FORCE_DEBUG'] === 'true');
    }
}
