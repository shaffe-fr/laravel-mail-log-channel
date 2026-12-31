<?php

namespace Shaffe\MailLogChannel;

use Shaffe\MailLogChannel\Monolog\Processors\ContextProcessor;

/**
 * Redacts the values whose name is sensitive, wherever the name appears.
 *
 * @internal
 */
class Redactor
{
    public const REDACTED = '[REDACTED]';

    /**
     * A value without spaces is taken as a whole: a password may contain the
     * characters that otherwise end a URL.
     */
    private const URL = '~^[a-z][a-z0-9+.-]*://[^ \t\r\n\f]+$|[a-z][a-z0-9+.-]*://[^ \t\r\n\f"<>]+~Di';

    /**
     * Parameters of URLs, of connection strings ("host=db password=x") and of
     * commands. The value may be quoted.
     */
    private const PARAMETER = '~((?:^|[?&#;, \t\r\n\f"\'(])([^=?&#;, \t\r\n\f"\'(<>]+)=)("[^"]*+"?|\'[^\']*+\'?|[^& \t\r\n\f"<>]*+)~';

    /**
     * A member of a JSON object. When the end of the value cannot be located,
     * the value extends to the end of the text.
     */
    private const MEMBER = '~("([^"\\\\ \t\r\n\f]+)"[ \t\r\n\f]*+:[ \t\r\n\f]*+)(?=["[{0-9-])(?:'
        .'(?<string>"(?:[^"\\\\]++|\\\\.)*+")'
        .'|(?<nested>[\[{](?:[^][{}"]++|(?&string)|(?&nested))*+[]}])'
        .'|-?[0-9][0-9.eE+-]*+'
        .'|.*+)~s';

    /** @var array<string, true> Normalized names. */
    private array $keys = [];

    /**
     * @param  array<int, string>  $keys  Names to redact, in addition to ContextProcessor::DEFAULT_REDACT_KEYS.
     */
    public function __construct(array $keys = [])
    {
        foreach (array_merge(ContextProcessor::DEFAULT_REDACT_KEYS, $keys) as $key) {
            $this->keys[$this->normalize($key)] = true;
        }
    }

    /**
     * Whether a key, or a segment of a nested one such as "user[password]" or
     * "auth.token.value", is sensitive.
     */
    public function isSensitive(int|string $key): bool
    {
        $key = $this->normalize((string) $key);

        if (isset($this->keys[$key])) {
            return true;
        }

        foreach (explode('.', strtr($key, '[]', '..')) as $segment) {
            if (isset($this->keys[$segment])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Redact a value of any type. Objects are read as they are displayed: in JSON.
     */
    public function value(mixed $value, int $depth = 0): mixed
    {
        if (is_string($value)) {
            return $this->text($value);
        }

        if (is_object($value)) {
            try {
                $decoded = json_decode(json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), true);
            } catch (\Throwable) {
                return '['.get_class($value).']';
            }

            // An object without public data stays displayed as {}.
            return $decoded === [] ? $value : $this->value($decoded, $depth);
        }

        if (! is_array($value)) {
            return $value;
        }

        // An array may contain a reference to itself.
        if ($depth >= 20) {
            return '[…]';
        }

        $result = [];
        foreach ($value as $key => $item) {
            $result[$key] = $this->isSensitive($key) ? self::REDACTED : $this->value($item, $depth + 1);
        }

        return $result;
    }

    /**
     * Redact what is named inside a text: the credentials and the parameters
     * of URLs, name=value pairs and JSON members.
     */
    public function text(string $text): string
    {
        // Most texts have none: skip the regular expressions.
        if (str_contains($text, '://')) {
            $text = $this->replace(self::URL, fn (array $match) => $this->withoutCredentials($match[0]), $text);
        }

        if (str_contains($text, '"') && str_contains($text, ':')) {
            $text = $this->members($text);
        }

        if (str_contains($text, '=')) {
            $text = $this->replace(
                self::PARAMETER,
                fn (array $match) => $match[1].$this->parameter($match[2], $match[3]),
                $text
            );
        }

        return $text;
    }

    /**
     * Redact the URL of a request.
     *
     * @param  array<string, mixed>  $routeParameters  The parameters found in the path.
     */
    public function url(string $url, array $routeParameters = []): string
    {
        [$path, $query] = explode('?', $url, 2) + [1 => null];

        foreach ($routeParameters as $name => $value) {
            if (is_string($value) && $value !== '' && $this->isSensitive($name)) {
                $segments = array_map(
                    fn (string $segment) => rawurldecode($segment) === $value ? self::REDACTED : $segment,
                    explode('/', $path)
                );
                $clean = implode('/', $segments);

                // The value may be a part of a segment, or contain slashes.
                $path = $clean !== $path
                    ? $clean
                    : str_replace([$value, rawurlencode($value)], self::REDACTED, $path);
            }
        }

        return $this->text($path).($query === null ? '' : '?'.$this->query($query));
    }

    /**
     * Render a command line, without the values of the sensitive options
     * ("--password=x", "--password x") and variables ("PASSWORD=x").
     *
     * @param  array<int, mixed>  $arguments
     */
    public function command(array $arguments): string
    {
        $output = [];
        $redactNext = false;

        foreach ($arguments as $argument) {
            $argument = (string) $argument;
            [$name, $value] = explode('=', $argument, 2) + [1 => null];
            $sensitive = $this->isSensitive($name);
            $isOption = str_starts_with($name, '-');

            if ($redactNext) {
                // Even if it looks like an option: a secret may start with a dash.
                $output[] = self::REDACTED;
            } elseif ($sensitive && $value !== null) {
                $output[] = $name.'='.self::REDACTED;
            } elseif ($isOption && $value !== null) {
                $output[] = $name.'='.$this->argument($value);
            } else {
                $output[] = $this->argument($argument);
            }

            $redactNext = $sensitive && $isOption && $value === null;
        }

        return implode(' ', $output);
    }

    private function normalize(string $key): string
    {
        // api_key, api-key and apiKey are the same name.
        return str_replace(['-', '_'], '', strtolower($key));
    }

    private function argument(string $argument): string
    {
        [$path, $query] = explode('?', $this->text($argument), 2) + [1 => null];

        // Unlike in a text, quotes do not end a parameter.
        return $path.($query === null ? '' : '?'.$this->query($query));
    }

    private function query(string $query): string
    {
        $parameters = array_map(function (string $parameter): string {
            [$name, $value] = explode('=', $parameter, 2) + [1 => null];

            return $value === null ? $parameter : $name.'='.$this->parameter($name, $value);
        }, explode('&', $query));

        return implode('&', $parameters);
    }

    /**
     * Clean the value of a parameter, which may itself be a URL, encoded or not.
     */
    private function parameter(string $name, string $value): string
    {
        if ($this->isSensitive(urldecode($name))) {
            return self::REDACTED;
        }

        if (str_contains($value, '%')) {
            $decoded = urldecode($value);
            $clean = $this->text($decoded);

            if ($clean !== $decoded) {
                return urlencode($clean);
            }
        }

        return $this->text($value);
    }

    /**
     * Redact the sensitive members of the JSON found in a text, which may be
     * surrounded by other content or incomplete.
     */
    private function members(string $text): string
    {
        $output = '';
        $offset = 0;

        // One at a time: a member which is not sensitive may contain some.
        while (($found = preg_match(self::MEMBER, $text, $match, PREG_OFFSET_CAPTURE, $offset)) === 1) {
            $valueStart = $match[1][1] + strlen($match[1][0]);
            $output .= substr($text, $offset, $valueStart - $offset);
            $offset = $valueStart;

            if ($this->isSensitive($match[2][0])) {
                $output .= '"'.self::REDACTED.'"';
                $offset = $match[0][1] + strlen($match[0][0]);
            }
        }

        return $found === false ? self::REDACTED : $output.substr($text, $offset);
    }

    private function withoutCredentials(string $url): string
    {
        [$scheme, $rest] = explode('://', $url, 2);
        $authority = substr($rest, 0, strcspn($rest, '/?#'));
        $at = strrpos($authority, '@');

        if ($at !== false) {
            return $scheme.'://'.substr($rest, $at + 1);
        }

        // "user:pa/ss@host": the credentials cannot be located.
        if (str_contains($rest, '@') && preg_match('~^(?!\[).*:[0-9]*[^0-9]~', $authority)) {
            return self::REDACTED;
        }

        return $url;
    }

    private function replace(string $pattern, callable $callback, string $text): string
    {
        // Null when the engine gives up: better hide a text than leak a secret.
        return preg_replace_callback($pattern, $callback, $text) ?? self::REDACTED;
    }
}
