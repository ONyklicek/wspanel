# Contributing to WSPanel

Thank you for helping. The developer documentation is part of the handbook:

- [Architecture](https://onyklicek.github.io/wspanel/en/developers/overview) –
  how the agent, the panel and the installer fit together
- [Development environment](https://onyklicek.github.io/wspanel/en/developers/environment) –
  running WSPanel on your machine
- [Conventions and contributing](https://onyklicek.github.io/wspanel/en/developers/conventions) –
  code style, translations, commits and pull requests
- [Testing](https://onyklicek.github.io/wspanel/en/developers/testing) and
  [CI and releases](https://onyklicek.github.io/wspanel/en/developers/releases)

Czech: <https://onyklicek.github.io/wspanel/developers/overview>.
The sources are in `docs-site/developers/` and `docs-site/en/developers/`.

In short:

1. Branch from `main`, one pull request per topic.
2. `make test` and `(cd panel && vendor/bin/pint --dirty)` before pushing.
3. Tests for every feature and fix; the handbook updated in both languages for
   anything users will see; `docs/openapi.yaml` for any REST API change
   (`docs/openapi-app.yaml` for the mobile API).

Please do not report security vulnerabilities in public issues; see the
[security model](https://onyklicek.github.io/wspanel/en/developers/security-model#reporting-a-vulnerability).
