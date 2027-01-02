<?php

/**
 * Minimal WP-CLI stubs for unit-testing WebPExpress\CLI without WP-CLI.
 *
 * Only loaded by tests that need it (see CliOptionsTest). WP_CLI::error()
 * throws instead of exiting, so tests can assert on the error message.
 */

if (!class_exists('WP_CLI_Command')) {
    class WP_CLI_Command
    {
    }
}

if (!class_exists('WP_CLI')) {
    class WP_CLI
    {
        public static function log($message)
        {
        }

        public static function error($message)
        {
            throw new \RuntimeException($message);
        }

        public static function colorize($message)
        {
            return $message;
        }
    }
}
