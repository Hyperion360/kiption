### Added
- `import:epub` takes `--unvalidated`: the story and its chapters stay hidden until an admin approves them.
- A Project Gutenberg EPUB now imports as a clean book. The license text, the title page, and the table of contents are left out, and chapters follow the book's own chapter headings even when the file packs several chapters together or cuts one in half.

### Fixed
- A line that ends in two spaces now keeps its line break when a chapter is shown, so poems, songs, and addresses no longer run together into one paragraph.
- Imported verse keeps one line per line. A line break followed by the file's own line ending used to become a paragraph break, and stacked spacer breaks became a run of empty paragraphs.
- An EPUB with many small files no longer runs out of memory during import.
- Imported italics and bold that run over a wrapped line or a line break now show as italics and bold, not as stray asterisks. An asterisk or underscore in the prose itself, such as a row of stars between scenes, stays as written.
- No mail is sent to a placeholder address (one under the reserved `.invalid` domain). A password reset or sign-in link asked for such an account answers as usual and sends nothing.
- EPUB import: verse set one `div` per line (Project Gutenberg's Beowulf) keeps its lines instead of running them together. Verse line numbers are dropped, and a marginal note becomes a short italic paragraph.
- EPUB import: the stray "Original" link left under a removed Project Gutenberg picture is dropped.
- Import: spaces before a line end in the source file no longer turn into a line break.
- Import: a book's name printed again at the foot of a chapter's file no longer closes the chapter.
