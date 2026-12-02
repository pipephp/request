# Changelog

All notable changes to `pipe/request`.

## Unreleased (planned 0.1.0)

### Breaking
- The request is a snapshot: `Request::fromGlobals()` / `getInstance()` read the superglobals once instead of on every call.
- `get()`/`post()` with a missing key return `null` (or the new `$default` argument) instead of the whole `$_GET`/`$_POST` array.
- `method()` always returns an upper-cased string (`"GET"` when unknown).
- `header()` lookups are case-insensitive and return `?string`.

### Added
- Constructor taking plain arrays and a raw body (tests, CLI, workers).
- `path()`, `json()`, `input()`, `isJson()`, `body()`, `cookie()`, `file()`, `files()`, `secure()`, `server()`.
- Form bodies of PUT/PATCH/DELETE requests are parsed by `post()`.
- `Pipe\UploadedFile` with `ok()`, `moveTo()` (via `move_uploaded_file`) and sanitised `clientName()`.

### Fixed
- `headers()` no longer depends on `getallheaders()`, which does not exist in the CLI SAPI.
- No implicitly nullable parameters (deprecated in PHP 8.4).

### Maintenance
- Requires PHP 8.2 or newer (`require.php` is now declared). Tested on PHP 8.2, 8.3, 8.4 and 8.5.
- Tests run on Pest 3 / PHPUnit 11 and fail on warnings, notices and deprecations; GitHub Actions CI added.
- README documents the full public API.
