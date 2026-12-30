# AES Key Wrap

AES key wrapping, with and without padding.

[![CI](https://github.com/Spomky-Labs/aes-key-wrap/actions/workflows/ci.yml/badge.svg)](https://github.com/Spomky-Labs/aes-key-wrap/actions/workflows/ci.yml)
[![Latest Stable Version](https://poser.pugx.org/spomky-labs/aes-key-wrap/v)](https://packagist.org/packages/spomky-labs/aes-key-wrap)
[![Total Downloads](https://poser.pugx.org/spomky-labs/aes-key-wrap/downloads)](https://packagist.org/packages/spomky-labs/aes-key-wrap)
[![License](https://poser.pugx.org/spomky-labs/aes-key-wrap/license)](https://packagist.org/packages/spomky-labs/aes-key-wrap)

A PHP library that wraps and unwraps keys with AES according to [RFC 3394](https://datatracker.ietf.org/doc/html/rfc3394)
(AES Key Wrap Algorithm) and [RFC 5649](https://datatracker.ietf.org/doc/html/rfc5649) (AES Key Wrap with Padding
Algorithm), with 128, 192 and 256-bit key encryption keys: `AESKW\A128KW`, `AESKW\A192KW` and `AESKW\A256KW`.

## Installation

```bash
composer require spomky-labs/aes-key-wrap
```

**Requirements:**
- PHP 8.0 or higher (tested with PHP 8.0 to 8.6)
- ext-openssl
- ext-mbstring

This project follows [semantic versioning](http://semver.org/) strictly.

## Documentation

The documentation is at **<https://docs.spomky-labs.com/aes-key-wrap/>**, one version per maintained branch.

* [Installation](https://docs.spomky-labs.com/aes-key-wrap/latest/the-project/installation/)
* [Usage](https://docs.spomky-labs.com/aes-key-wrap/latest/usage/) — wrapping and unwrapping a key, with or without padding.
* [Contributing](https://docs.spomky-labs.com/aes-key-wrap/latest/the-project/contributing/)
* [The release process](https://docs.spomky-labs.com/aes-key-wrap/latest/the-project/the-release-process/)

## Contributing

Contributions are welcome! Here's how you can help:

- Report bugs and request features via [GitHub Issues](https://github.com/Spomky-Labs/aes-key-wrap/issues)
- Fix [issues labeled "help wanted"](https://github.com/Spomky-Labs/aes-key-wrap/issues?q=is%3Aissue+is%3Aopen+label%3A%22help+wanted%22)
- Improve documentation
- Submit pull requests

Please read our [contribution guidelines](.github/CONTRIBUTING.md) before submitting.

If you discover a security vulnerability, please **do not use the bug tracker**: follow the
[security policy](SECURITY.md) instead.

## Support

If you find this project valuable, consider supporting its development:

- [Become a GitHub Sponsor](https://github.com/sponsors/Spomky)
- [Support via Patreon](https://www.patreon.com/FlorentMorselli)

## License

This project is released under the [MIT License](LICENSE).

---

**Maintained by:** [Florent Morselli](https://github.com/Spomky) and [contributors](https://github.com/Spomky-Labs/aes-key-wrap/contributors)
