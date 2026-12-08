'use strict';

// Entry point for `node --test tests/js/`. Node 24 does not expand a directory argument: it runs the
// path as a module, which resolves to this index.js. It loads every *.test.mjs here, so the command
// runs the whole suite. `node --test "tests/js/*.test.mjs"` works too; this file is not a test pattern
// match, so nothing runs twice. No npm dependencies (see tests/js/helpers.mjs).

const fs = require('node:fs');
const path = require('node:path');
const { pathToFileURL } = require('node:url');

(async () => {
    const files = fs.readdirSync(__dirname).filter((name) => name.endsWith('.test.mjs')).sort();
    for (const file of files) {
        await import(pathToFileURL(path.join(__dirname, file)).href);
    }
})().catch((error) => {
    console.error(error);
    process.exitCode = 1;
});
