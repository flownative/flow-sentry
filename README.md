[![MIT license](http://img.shields.io/badge/license-MIT-brightgreen.svg)](http://opensource.org/licenses/MIT)
[![Packagist](https://img.shields.io/packagist/v/flownative/sentry.svg)](https://packagist.org/packages/flownative/sentry)
[![Maintenance level: Love](https://img.shields.io/badge/maintenance-%E2%99%A1%E2%99%A1%E2%99%A1-ff69b4.svg)](https://www.flownative.com/en/products/open-source.html)

# Sentry integration for Flow 8.x and 9.x

This [Flow](https://flow.neos.io) package allows you to automate
reporting of errors to [Sentry](https://www.sentry.io)

## Key Features

This package makes sure that throwables and exceptions logged in a Flow
application also end up in Sentry. This is done by implementing Flow's
`ThrowableStorageInterface` and configuring the default implementation.

This packages takes some extra care to  clean up paths and filenames of
stacktraces so you get a good overview while looking at an issue in the
Sentry UI.

## Installation

The Sentry integration is installed as a regular Flow package via
Composer. For your existing project, simply include `flownative/sentry`
into the dependencies of your Flow or Neos distribution:

```bash
$ composer require flownative/sentry
```

## Configuration

You need to at least specify a DSN to be used as a logging target. Apart
from that, you can configure the Sentry environment and release. These
options can either be set in the Flow settings or, more conveniently, by
setting the respective environment variables:

- `SENTRY_DSN`
- `SENTRY_ENVIRONMENT`
- `SENTRY_RELEASE`

The package uses these environment variables by default in the settings:

```yaml
Flownative:
  Sentry:
    dsn: "%env:SENTRY_DSN%"
    environment: "%env:SENTRY_ENVIRONMENT%"
    release: "%env:SENTRY_RELEASE%"
```

The error sample rate of Sentry can be set using

```yaml
Flownative:
  Sentry:
    sampleRate: 1
```

The default is 1 – 100% percent of all errors are sampled.

The traces sample rate for performance monitoring can be set using

```yaml
Flownative:
  Sentry:
    tracesSampleRate: 0.25
```

The default is 0 – performance tracing is disabled. Set a value between 0 and 1
to enable tracing (e.g. 0.25 for 25% of transactions).

The PHP error level for errors automatically detected by the Sentry SDK can
be set using:

```yaml
Flownative:
  Sentry:
    errorLevel: '%E_ERROR%'
```

The default is `null`, that makes Sentry use the value returned by the
`error_reporting()` function. The available error levels are documented at
[PHP error constants](https://www.php.net/manual/en/errorfunc.constants.php).

**Beware:** a low error log level can lead to your application not loading
anymore and your Sentry account being flooded with error messages.

Throwables (which include exceptions and runtime errors) are logged as Sentry events.
You may configure some exclusions that should not be recorded:
- Exception types
- Exception message regular expressions
- Exception codes
- Exception file path prefixes (relative to the `FLOW_PATH_ROOT`) by error level

```yaml
Flownative:
  Sentry:
    capture:
      excludeExceptionTypes:
        'Neos\Flow\Mvc\Controller\Exception\InvalidControllerException': true
      excludeExceptionMessagePatterns:
          - '/^Warning: fopen\(.*/'
      excludeExceptionCodes:
          - 1391972021
      excludeExceptionFilePathPrefixesByErrorLevel:
        'E_WARNING | E_DEPRECATED | E_USER_DEPRECATED':
          - 'Packages/Libraries/'
```

The file path exclusion applies to `ErrorException`s, because only these have
an error level. That is how the Sentry SDK reports PHP warnings, notices and
deprecations. Any other throwable is never excluded by this setting, even if
`E_ERROR` is configured. Each key names one or more levels, separated by `|`.
A number is taken as a bitmask, and a name which is no PHP error level leads to
a warning in the system log when Sentry is set up.

Levels listed in Flow's `Neos.Flow.error.errorHandler.exceptionalErrors` are
reported twice: as an `ErrorException`, which this setting can exclude, and as
the exception Flow then throws, which it cannot. The Development and Testing
contexts of Flow list `E_WARNING` there by default.

Classes proxied by Flow are reported from `Data/Temporary/`, not from their
package, so a prefix like `Packages/Application/` does not match errors raised
in them.

By default all Flow exceptions with a status code of 404 are ignored. In case
you want to see those in Sentry, you can include them case-by-case like so:

```yaml
Flownative:
  Sentry:
    capture:
      excludeExceptionTypes:
        'Neos\Flow\Mvc\Controller\Exception\InvalidControllerException': false
        'Neos\Flow\Mvc\Exception\NoSuchControllerException': false
```

Arbitrary SDK options can be set as well, with some options being reserved for
internal use:

```yaml
Flownative:
  Sentry:
    sdkOptions:
      max_request_body_size: 'never'
      send_default_pii: false
      in_app_exclude:
        - '/path/to/Packages/Libraries/acme/package/'
```

Reserved options are:

- `before_send`
- `before_send_transaction`
- `before_send_check_in`
- `before_send_log`
- `before_send_metrics`
- `ignore_exceptions`
- `integrations`
- `default_integrations`

## Redacting values

Stack frames show objects through `__toString()` and `jsonSerialize()`, so value
objects holding personal data or secrets reach Sentry as they are. Name the
classes or interfaces which must not show their value:

```yaml
Flownative:
  Sentry:
    redaction:
      types:
        'Acme\Shop\Domain\PersonalData': true
        'Acme\Shop\Domain\EmailAddress': true
```

A type matches through `instanceof`, so subclasses and implementers of an
interface are included, and your domain code does not need to know about this
package. An object of such a type is sent like this, in stack frames, extra
data, contexts and breadcrumbs:

```json
{
    "__class": "Acme\\Shop\\Domain\\EmailAddress",
    "__shape": "16 characters, 16 bytes, UTF-8, NFC, unusual U+200B"
}
```

The shape tells apart the empty string, broken encoding or an invisible
character without showing the value. It is taken from the object's string form,
else from its JSON form. An object with neither is sent with its class only.
The `__shape` text is meant for people reading an event: its wording may change
between releases, so do not parse it.

A type that is no class or interface matches nothing, so its objects go out as
they are. Write single backslashes in single quotes, as above. The system log
then gets a warning when the client starts, naming the type.

No type is redacted by default. Only objects are covered: a plain string
argument is still shown, and so is the string or JSON form of an object of
another type which holds a redacted one (`__string`, `__json`).

## Additional Data

Exceptions declared in an application can optionally implement
`WithAdditionalDataInterface` provided by this package. If they do, the
array returned by `getAdditionalData()` will be visible in the "additional
data" section in Sentry.

Note that the array must only contain values of simple types, such as
strings, booleans or integers.

## Logging integration

### Breadcrumb handler

This package configures a logging backend to add messages as breadcrumbs to
be sent to Sentry when an exception happens. This provides more information
on what happened before an exception.

If you want to include the security and query logging into this handling,
feel free to add this to the Flow settings:

```yaml
Neos:
  Flow:
    log:
      psr3:
        Neos\Flow\Log\PsrLoggerFactory:
          securityLogger:
            default:
              class: 'Flownative\Sentry\Log\SentryFileBackend'
          sqlLogger:
            default:
              class: 'Flownative\Sentry\Log\SentryFileBackend'
```

For more information on breadcrumbs see the Sentry documentation at
https://docs.sentry.io/platforms/php/enriching-events/breadcrumbs/

### Monolog

In case you want to store all log messages in Sentry, one way is to configure
Flow to use monolog for logging and then add the `Sentry\Monolog\Handler` to
the setup.

Keep in mind that the breadcrumb handler provided by this package might be
disabled when doing this, depending on your configuration. Sentry provides
a monolog integration for that purpose, see `Sentry\Monolog\BreadcrumbHandler`
and https://docs.sentry.io/platforms/php/integrations/monolog/. 

## Duplicate events

A Flow application has two ways into Sentry: the listeners the Sentry SDK
registers for uncaught exceptions and PHP errors, and Flow's exception
handling, which passes throwables to this package. One incident can therefore
produce two events, the one of the SDK with less context. Three settings
prevent that:

```yaml
Flownative:
  Sentry:
    captureUncaughtExceptions: false
    capturePhpErrors: false
    capture:
      deduplicateThrowables: 'same'
```

- `captureUncaughtExceptions: false` removes the SDK's listener for uncaught
  exceptions, so they are captured once, through Flow. Exceptions whose
  rendering group sets `logException: false` (404 and 410 by default) are then
  not captured at all.
- `capturePhpErrors: false` removes the SDK's listener for PHP errors, so errors
  which Flow turns into exceptions (`exceptionalErrors`) are captured once, as
  exceptions. Warnings and notices then create no events of their own, and
  `errorLevel` only selects which fatal errors are captured at shutdown.
  `capture_silenced_errors` has no effect without this listener.
- `capture.deduplicateThrowables` skips a throwable which was already captured
  in the same process. With `same`, that is a throwable which was captured
  itself, or as the previous of another one, as when code logs an exception and
  throws it on. With `previous`, it is also a throwable which has a captured one
  in its `getPrevious()` chain, as when Flow's Doctrine `Query` logs the driver
  exception and throws a new one wrapping it. A wrapper can add information of
  its own, which `previous` then drops.

All three default to the previous behavior. The SDK captures an uncaught
exception before it passes it on to Flow, so with its listener registered,
`deduplicateThrowables` keeps the event of the SDK and skips the one of Flow:
use it together with `captureUncaughtExceptions: false`.

The setting `integrations` cannot be set in `sdkOptions`, as this package
manages it.

## Exception dump files

By default, a throwable reported to Sentry leaves no dump file in
`Data/Logs/Exceptions`. To write one for every throwable as well, set the option
`writeDumpFiles` of the throwable storage:

```yaml
Neos:
  Flow:
    log:
      throwables:
        optionsByImplementation:
          'Flownative\Sentry\Log\SentryStorage':
            writeDumpFiles: true
```

The default is `false`. Whatever the option says, a dump file is written when
no Sentry client is available, no DSN is set, or capturing fails, so the details
of the throwable are not lost. A throwable excluded by the `capture` settings, or
dropped by `sampleRate`, counts as handled and writes none. If the dump file
cannot be written, the throwable is still reported to Sentry and the returned
message says what went wrong.

`storagePath`, `maximumThrowableDumpAge` and `maximumThrowableDumpCount` in the
same options work as for Flow's own `FileStorage`. Without a path the files go to
`Data/Logs/Exceptions`, and an age or count of `0` turns off that cleanup; this
package sets 30 days and 10,000 files, as Flow does.

Dump files hold request data and stack traces in clear text on disk, and
`redaction.types` does not apply to them.

## Running the tests

The unit tests run from a Flow distribution which has this package installed
from source:

```bash
bin/phpunit --bootstrap Packages/Libraries/autoload.php Packages/Application/Flownative.Sentry/Tests/Unit
```

## Testing the Client

This package provides a command controller which allows you to log a
test message and a test exception.

Run the following command in your terminal to test your configuration:

```
./flow sentry:test
Testing Sentry setup …
Using the following configuration:
+-------------+----------------------------------------------------------+
| Option      | Value                                                    |
+-------------+----------------------------------------------------------+
| DSN         | https://abc123456789abcdef1234567890ab@sentry.io/1234567 |
| Environment | development                                              |
| Release     | dev                                                      |
| Server Name | test_container                                           |
| Sample Rate | 1                                                        |
+-------------+----------------------------------------------------------+

This command will now throw an exception for testing purposes.

Test exception in ThrowingClass

  Type: Flownative\Sentry\Test\SentryClientTestException
  Code: 1662712736
  File: Data/Temporary/Development/SubContextBeach/SubContextInstance/Cache/Code/Fl
        ow_Object_Classes/Flownative_Sentry_Test_ThrowingClass.php
  Line: 41

Nested exception:
Test "previous" exception in ThrowingClass

  Type: RuntimeException
  Code: 1662712735
  File: Data/Temporary/Development/SubContextBeach/SubContextInstance/Cache/Code/Fl
        ow_Object_Classes/Flownative_Sentry_Test_ThrowingClass.php
  Line: 40

Open Data/Logs/Exceptions/202411181211403b652e.txt for a full stack trace.
```

Flow prints that last line for every logged exception. The file only exists
when a dump file was written (see "Exception dump files"); with the default
settings and a working DSN, the stack trace is in Sentry.

There are two more test modes for message capturing and error handling:

- `./flow sentry:test --mode message`
- `./flow sentry:test --mode error`
