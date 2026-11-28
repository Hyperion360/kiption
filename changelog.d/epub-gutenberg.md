### Added
- `import:epub` takes `--unvalidated`: the story and its chapters stay hidden until an admin approves them.
- A Project Gutenberg EPUB now imports as a clean book. The license text, the title page, and the table of contents are left out, and chapters follow the book's own chapter headings even when the file packs several chapters together or cuts one in half.

### Fixed
- A line that ends in two spaces now keeps its line break when a chapter is shown, so poems, songs, and addresses no longer run together into one paragraph.
