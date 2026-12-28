<?php

namespace Assegai\Core\Util;

use Assegai\Core\ApplicationPaths;
use Assegai\Core\Config\ProjectConfig;
use Assegai\Core\Runtimes\RuntimeContext;
/**
 * The Paths class. Contains utility methods for working with paths.
 *
 * @package Assegai\Core\Util
 */
final class Paths
{
  /**
   * Constructs a new Paths instance.
   */
  private final function __construct()
  {
  }

  /**
   * Returns the directory where the configuration files are stored.
   *
   * @return string The directory where the configuration files are stored.
   */
  public static function getConfigDirectory(): string
  {
    return self::resolveApplicationPaths()?->configurationDirectory ?? self::getWorkingDirectory() . '/config';
  }

  /**
   * Returns the current working directory.
   *
   * @return string The current working directory.
   */
  public static function getWorkingDirectory(): string
  {
    if ($paths = self::resolveApplicationPaths()) {
      return $paths->applicationRoot;
    }
    return self::getDefaultWorkingDirectory();
  }

  /** Resolve legacy bootstrap selection without inheriting another app's active context. */
  public static function getDefaultWorkingDirectory(): string
  {
    $workingDirectory = getenv('ASSEGAI_WORKING_DIR');

    if (is_string($workingDirectory) && trim($workingDirectory) !== '') {
      return $workingDirectory;
    }

    return getcwd() ?: '';
  }

  public static function resolveApplicationPaths(): ?ApplicationPaths
  {
    return RuntimeContext::get(ApplicationPaths::class);
  }

  /** @deprecated Use resolveApplicationPaths() instead. Scheduled for removal in Assegai Core 0.13.0. */
  public static function application(): ?ApplicationPaths
  {
    return self::resolveApplicationPaths();
  }

  public static function getStateDirectory(): string
  {
    return self::resolveApplicationPaths()?->stateDirectory ?? (getcwd() ?: '.');
  }

  public static function getLogDirectory(): string
  {
    return self::getStateDirectory() . '/logs';
  }

  public static function getCacheDirectory(): string
  {
    return self::getStateDirectory() . '/cache';
  }

  public static function getSessionDirectory(): string
  {
    return self::getStateDirectory() . '/sessions';
  }

  public static function getUploadDirectory(): string
  {
    return self::resolveApplicationPaths()?->hasExplicitStateDirectory
      ? self::getStateDirectory() . '/uploads'
      : DEFAULT_STORAGE_PATH;
  }

  /**
   * Returns the directory where the language files are stored.
   *
   * @return string The directory where the language files are stored.
   */
  public static function getLangDirectory(): string
  {
    return (self::resolveApplicationPaths()?->runtimeRoot ?? self::getWorkingDirectory()) . '/lang';
  }

  /**
   * Returns the directory where the views are stored.
   *
   * @return string The directory where the views are stored.
   */
  public static function getViewDirectory(): string
  {
    return self::join(self::getSourceDirectory(), 'Views');
  }

  /** Active applications own source selection; standalone callers can retain their existing root. */
  public static function getSourceDirectory(?string $standaloneDirectory = null): string
  {
    return self::resolveApplicationPaths()?->sourceDirectory
      ?? ProjectConfig::resolveSourceDirectory($standaloneDirectory ?? self::getWorkingDirectory());
  }

  /**
   * Joins the given paths.
   *
   * @param string ...$paths The paths to join.
   * @return string The joined path.
   */
  public static function join(string ...$paths): string
  {
    $path = '';

    foreach ($paths as $p) {
      if (is_string($p)) {
        $path .= "/$p";
      }
    }

    $path = preg_replace('/\/+/', '/', $path);

    return rtrim(is_string($path) ? $path : '', '/');
  }

  /**
   * Returns the directory where the public files are stored.
   *
   * @param string|null $filename The filename to append to the path.
   * @return string The directory where the public files are stored.
   */
  public static function getPublicPath(?string $filename = ''): string
  {
    if ($filename) {
      $filename = parse_url($filename, PHP_URL_PATH) ?: $filename;
    }

    return self::join(self::resolveApplicationPaths()?->runtimeRoot ?? self::getWorkingDirectory(), 'public', $filename ?? '');
  }

  /**
   * Returns the mime type of the given file.
   *
   * @param string $filename The filename to get the mime type of.
   * @param string|null $filePrefix Sample from an already opened file, when available.
   * @return string The mime type of the given file.
   */
  public static function getMimeType(string $filename, ?string $filePrefix = null): string
  {
    $mimeType = $filePrefix === null
      ? mime_content_type($filename)
      : (new \finfo(FILEINFO_MIME_TYPE))->buffer($filePrefix);
    return match (strtolower(pathinfo($filename, PATHINFO_EXTENSION))) {
      'js' => 'text/javascript',
      'json' => 'application/json',
      'css' => 'text/css',
      'csv' => 'text/csv',
      'doc' => 'application/msword',
      'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
      'htm', 'html' => 'text/html',
      'bmp' => 'image/bmp',
      'gif' => 'image/gif',
      'ico' => 'image/vnd.microsoft.icon',
      'jpeg', 'jpg' => 'image/jpeg',
      'mp3' => 'audio/mpeg',
      'm4a' => 'audio/mp4',
      'mp4' => in_array($mimeType, ['audio/mp4', 'audio/x-m4a'], true) ? 'audio/mp4' : 'video/mp4',
      'mpeg' => 'video/mpeg',
      'ods' => 'application/vnd.oasis.opendocument.spreadsheet',
      'odt' => 'application/vnd.oasis.opendocument.text',
      'oga' => 'audio/ogg',
      'ogv' => 'video/ogg',
      'ogx' => 'application/ogg',
      'png' => 'image/png',
      'pdf' => 'application/pdf',
      'php' => 'application/x-httpd-php',
      'rtf' => 'application/rtf',
      'ts' => 'video/mp2t',
      'ttf' => 'font/ttf',
      'txt' => 'text/plain',
      'wav' => 'audio/wav',
      'weba' => 'audio/webm',
      'webm' => $mimeType === 'audio/webm' ? 'audio/webm' : 'video/webm',
      'webp' => 'image/webp',
      'woff' => 'font/woff',
      'woff2' => 'font/woff2',
      'xhtml' => 'application/xhtml+xml',
      'xls' => 'application/vnd.ms-excel',
      'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
      'xml' => 'application/xml',
      '7z' => 'application/x-7z-compressed',
      default => is_string($mimeType) ? $mimeType : 'application/octet-stream',
    };
  }
}
