# Persian Search & Normalization

| Canonical repo: https://github.com/asgarimehdi/h-dashboard (base branch `beta`).
| Every clone of it is a fork — never hardcode a fork URL or branch, read
| `git remote -v` / `git branch --show-current` first.
| Split out of `AGENTS.md` on 2026-10-16; that file keeps the one-line rules and
| the map of where each topic lives.

Everything the search stack needs. `normalizeForSearch()` / `escapeLikeWildcards()` /
`foldSeparatorsSql()` / `foldedTerm()` live in `app/Traits/PersianNormalizer.php`; the models
normalize on save carry the PersianNormalizer trait.

| Gotcha | Details |
|---|---|
| Search | Multi-word queries split and matched independently via `scopeFilterSearch` |
| `PersianNormalizer` trait | Located at `app/Traits/PersianNormalizer.php`. Methods: `normalizeForSearch()` (Arabic→Persian + Unicode), `escapeLikeWildcards()`, `normalizeForQuery()` (normalize + escape combined) |
| `LIKE '%term%'` is index-seekable only on a **stored** folded column | A bare `LIKE '%…%'` on an unfolded column is a Seq Scan (or, with a trigram index, a Bitmap Index Scan — trigram indexes do serve infix `LIKE`). Wrapping the column in `foldSeparatorsSql()` at query time is **never** index-seekable, not even by a trigram index on the expression, and its lossy recheck would re-run the eight fold calls per candidate row — so never fold at query time on `persons`/`units`/`semats`; use the stored column. `units` (834 rows) and `semats` (56 rows) are small enough that the planner legitimately picks a Seq Scan: only parity matters there, not the plan shape |
| Build the search term list ONCE, from `normalizeForSearch()` — never index a second list by its positions | `normalizeForSearch()` maps ZWNJ/ZWJ **and** any `\s+` run to a SPACE, so a Persian compound like «خانه بهداشت» or «حرفه ای» yields **more** terms than the raw string has words. Building `$rawTerms`/`$foldedTerms` from the raw string and reading `$foldedTerms[$i]` at `$terms`' positions walks off the end: `ErrorException: Undefined array key` → 500 on `GET /kargozini/persons/export` for anyone typing a ZWNJ compound and clicking «خروجی اکسل» (regression from #815, fixed by #940). Split `normalizeForSearch($search)` once and call `foldedTerm($term)` **inside** the loop, exactly like `resources/views/livewire/kargozini/person.blade.php`. Do **not** derive the list from `normalizeForQuery()` and fold again — that output is already escaped, so the second `escapeLikeWildcards()` double-escapes `%`/`_` into `\%\%` and the search silently stops matching |
