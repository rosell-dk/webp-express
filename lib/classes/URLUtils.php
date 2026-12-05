<?php

namespace WebPExpress;

class URLUtils {

    /**
     * Build a URL from its components.
     *
     * @param array $parts Components as returned by parse_url().
     * @return string|false
     */
    public static function buildUrl($parts) {
        if (!isset($parts['host'])) {
            return false;
        }

        $url = '';

        if (isset($parts['scheme'])) {
            $url .= $parts['scheme'] . '://';
        }

        if (isset($parts['user'])) {
            $url .= $parts['user'];

            if (isset($parts['pass'])) {
                $url .= ':' . $parts['pass'];
            }

            $url .= '@';
        }

        $host = $parts['host'];

        // IPv6 addresses need brackets in URLs
        if (strpos($host, ':') !== false && $host[0] !== '[') {
            $host = '[' . $host . ']';
        }

        $url .= $host;

        if (isset($parts['port'])) {
            $url .= ':' . $parts['port'];
        }

        $url .= isset($parts['path']) ? $parts['path'] : '';

        if (isset($parts['query'])) {
            $url .= '?' . $parts['query'];
        }

        if (isset($parts['fragment'])) {
            $url .= '#' . $parts['fragment'];
        }

        return $url;
    }


    /**
     * Replace the host and port of a URL.
     *
     * Passing null as port removes any existing port.
     *
     * @param string $url
     * @param string $host
     * @param int|null $port
     * @return string|false
     */
    public static function replaceHostAndPort($url, $host, $port = null) {
        $parts = parse_url($url);

        if ($parts === false || !isset($parts['host'])) {
            return false;
        }

        $parts['host'] = $host;

        if ($port === null) {
            unset($parts['port']);
        } else {
            $parts['port'] = $port;
        }

        return self::buildUrl($parts);
    }
}