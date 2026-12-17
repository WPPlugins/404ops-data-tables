# Bundled typefaces

Both faces are **SIL Open Font License 1.1**, which is GPL-compatible, so they
ship inside the plugin zips. Full licence text sits beside each file and must
stay with it — wp.org's review checks that bundled binaries carry their
licence.

| File | Family | Upstream |
|---|---|---|
| `space-grotesk-latin.woff2` | Space Grotesk | https://github.com/floriankarsten/space-grotesk |
| `jetbrains-mono-latin.woff2` | JetBrains Mono | https://github.com/JetBrains/JetBrainsMono |

**These are variable fonts, Latin subset only.** One file per family covers the
whole 400–700 range the design language uses, which is why there are two files
and not five. 52 KB for both, and they load on admin screens only — never on
the front end, and never for a logged-out visitor.

**They are not loaded from Google's CDN**, and must not be. wp.org forbids
calling third-party hosts for assets, and doing so also sends the visitor's IP
to Google, which is the reason the German courts ruled against embedded Google
Fonts in 2022. Self-hosting is the only correct way to ship these.

To refresh them, take the `latin` subset URLs from the Google Fonts css2 API
(they serve the same OFL binaries) and keep the licence files in step.
