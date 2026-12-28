<?php

namespace Assegai\Core\Util\Debug;

use Assegai\Core\Util\Debug\Console\Enumerations\Color;
use Assegai\Core\Util\Paths;
use RuntimeException;

defined('STDOUT') or define('STDOUT', fopen('php://stdout', 'wb'));
defined('STDERR') or define('STDERR', fopen('php://stderr', 'wb'));
defined('DEFAULT_LOG_FILE') or define('DEFAULT_LOG_FILE', getcwd() . '/logs/assegai.log');
defined('DEFAULT_ERROR_LOG') or define('DEFAULT_ERROR_LOG', getcwd() . '/logs/assegai.log');

/**
 * Class Log
 * @package Assegai\Core\Util\Debug
 */
class Log
{
  /**
   * Initializes the log directory.
   *
   * @throws RuntimeException
   */
  public static function init(): void
  {
    $logFile = self::resolveLogFilename();
    $errorFile = self::resolveErrorFilename();
    $logDir = dirname($logFile);
    $errorDir = dirname($errorFile);
    self::ensureDirectoryExists($logDir);
    self::ensureFileExists($logFile);

    if ($errorDir !== $logDir) {
      self::ensureDirectoryExists($errorDir);
    }

    if ($errorFile !== $logFile) {
      self::ensureFileExists($errorFile);
    }
  }

  private static function resolveLogFilename(): string
  {
    return Paths::resolveApplicationPaths()?->hasExplicitStateDirectory
      ? Paths::getLogDirectory() . '/assegai.log'
      : DEFAULT_LOG_FILE;
  }

  private static function resolveErrorFilename(): string
  {
    return Paths::resolveApplicationPaths()?->hasExplicitStateDirectory
      ? Paths::getLogDirectory() . '/assegai.log'
      : DEFAULT_ERROR_LOG;
  }

  /**
   * Ensures the target log directory exists.
   *
   * @param string $directory
   * @return void
   */
  private static function ensureDirectoryExists(string $directory): void
  {
    clearstatcache(true, $directory);

    if (is_dir($directory)) {
      return;
    }

    $mkdirResult = false;
    set_error_handler(static function (int $errno, string $errstr) use ($directory): bool {
      if ($errno === E_WARNING && str_contains($errstr, 'File exists')) {
        clearstatcache(true, $directory);
        return is_dir($directory);
      }

      return false;
    });

    try {
      $mkdirResult = mkdir($directory, 0777, true);
    } finally {
      restore_error_handler();
    }

    if (!$mkdirResult) {
      clearstatcache(true, $directory);

      if (!is_dir($directory)) {
        throw new RuntimeException('Failed to create the log directory.');
      }
    }
  }

  /**
   * Ensures the target log file exists.
   *
   * @param string $filename
   * @return void
   */
  private static function ensureFileExists(string $filename): void
  {
    clearstatcache(true, $filename);

    if (file_exists($filename)) {
      return;
    }

    if (!@touch($filename)) {
      clearstatcache(true, $filename);

      if (!file_exists($filename)) {
        throw new RuntimeException('Failed to create the log file.');
      }
    }
  }

  public static function sprint(string $tag, string $message, bool $outputHTML = false, Color $color = Color::BLUE): string
  {
    $output = sprintf("<h3 style='color: %s'>%s: </h3><p>%s</p>\n" . PHP_EOL, $color->getName(), $tag, $message);
    return $outputHTML ? $output : strip_tags($output);
  }

  public static function print(string $tag, string $message, bool $outputHTML = false, Color $color = Color::BLUE): void
  {
    echo self::sprint($tag, $message, $outputHTML, $color);
  }

  /**
   * Logs a debug message.
   *
   * @param string $tag
   * @param string $message
   */
  public static function debug(string $tag, string $message): void
  {
    error_log(
      sprintf("%sD/%s:\n%s%s\n" . PHP_EOL, Color::BLUE->value, $tag, Color::RESET->value, $message),
      3,
      self::resolveLogFilename()
    );
  }

  /**
   * Logs an info message.
   *
   * @param string $tag
   * @param string $message
   */
  public static function info(string $tag, string $message): void
  {
    error_log(
      sprintf("%sI/%s:\n%s%s\n" . PHP_EOL, Color::BLUE->value, $tag, Color::RESET->value, $message),
      3,
      self::resolveLogFilename()
    );
  }

  /**
   * Logs a warning message.
   *
   * @param string $tag
   * @param string $message
   */
  public static function warn(string $tag, string $message): void
  {
    error_log(
      sprintf("%sW/%s:\n%s%s\n" . PHP_EOL, Color::BLUE->value, $tag, Color::RESET->value, $message),
      3,
      self::resolveLogFilename()
    );
  }

  /**
   * Logs an error message.
   *
   * @param string $tag
   * @param string $message
   * @param int $type
   * @param string|null $destination
   * @param string|null $headers
   */
  public static function error(string $tag, string $message, int $type = 3, ?string $destination = null, ?string $headers = null): void
  {
    error_log(
      sprintf("%sE/%s:\n%s%s\n" . PHP_EOL, Color::RED->value, $tag, Color::RESET->value, $message),
      $type,
      $destination ?? self::resolveErrorFilename(),
      $headers
    );
  }
}
