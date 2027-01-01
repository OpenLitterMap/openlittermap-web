# 2027-01-01

## Public

We closed out 2026 with help from two new open-source contributors. Thank you TomasVotruba and luxiaoyu070! Their work modernises our automated tests, speeds up our checks, and fixes links on our project page. OpenLitterMap is more reliable for it. Happy New Year 🌍

## Community contributions

- Upgraded PHPUnit from 11 to 13 and replaced docblock test annotations with PHP attributes (`#[Test]`, `#[DataProvider]`) across 37 test files — @TomasVotruba, PR #734 (v5.22.3)
- Narrowed test assertions: `assertSame()` on scalars, `assertCount()`, `assertInstanceOf()` and specific asserts in place of `assertTrue()` comparisons — @TomasVotruba, PR #737 (v5.22.3)
- Removed `@param`/`@return` docblock tags that repeat native types, added types to class constants and `void` return types to closures — @TomasVotruba, PRs #736, #738, #739 (v5.22.3)
- README: linked the publication count and privacy summary to the live site — @luxiaoyu070, PR #735 (v5.22.3)
- BOOP: bumped to v5.22.3; updated the PHPUnit version in `AGENTS.md` and the PHPUnit 13 attribute/assert conventions in the testing-patterns skill (v5.22.3)
