### Fixed
- Visitors who carry only Cloudflare's own cookies, such as the one set after a security check, get the fast cached page again. Before, those cookies turned the page cache off for them and started a session.
- Pages served by the optional Apache cache block carry the same caching headers as pages served by PHP, so browsers recheck a page instead of keeping an old copy.
- The guides no longer say eFiction is unmaintained. It started releasing again in October 2026.
