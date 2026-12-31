#!/usr/bin/env node

// Build the asset with moosh 2 (https://github.com/tmuras/moosh, branch 2.x)
// that the console downloads when it is first used: its code and its Composer
// dependencies, at the commit of src/shared/console-commands.js.
// See docs/architecture/adr/ADR-0057-moosh-console.md.

import { execFileSync } from "node:child_process";
import {
  existsSync,
  mkdirSync,
  mkdtempSync,
  readdirSync,
  readFileSync,
  renameSync,
  rmSync,
  writeFileSync,
} from "node:fs";
import { tmpdir } from "node:os";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import zlib from "node:zlib";
import { MOOSH_ASSET, MOOSH_COMMIT } from "../src/shared/console-commands.js";
import { createUstarTar, normalizeEntries } from "./lib/tar-ustar.mjs";

const repoDir = resolve(dirname(fileURLToPath(import.meta.url)), "..");
const target = resolve(repoDir, MOOSH_ASSET);

if (existsSync(target)) {
  console.log(`moosh is already in ${target}.`);
} else {
  const work = mkdtempSync(join(tmpdir(), "moosh-"));
  try {
    const url = `https://codeload.github.com/tmuras/moosh/tar.gz/${MOOSH_COMMIT}`;
    const response = await fetch(url);
    if (!response.ok) {
      throw new Error(`Unable to download ${url}: ${response.status}`);
    }
    const archive = join(work, "moosh.tar.gz");
    writeFileSync(archive, Buffer.from(await response.arrayBuffer()));
    execFileSync("tar", ["-xzf", archive, "-C", work, "--strip-components=1"]);
    execFileSync(
      "composer",
      [
        "install",
        `--working-dir=${work}`,
        "--no-dev",
        "--prefer-dist",
        "--no-interaction",
        "--no-progress",
        "--no-scripts",
        "--ignore-platform-reqs",
      ],
      { stdio: ["ignore", "ignore", "inherit"] },
    );

    const files = {};
    for (const folder of ["src", "vendor"]) {
      for (const entry of readdirSync(join(work, folder), {
        recursive: true,
        withFileTypes: true,
      })) {
        // Composer's vendor/bin has links, which the tar cannot hold.
        if (entry.isFile()) {
          const path = join(entry.parentPath, entry.name);
          files[path.slice(work.length + 1)] = readFileSync(path);
        }
      }
    }
    files.LICENSE = readFileSync(join(work, "LICENSE"));
    const tar = createUstarTar(normalizeEntries(files), { mtime: 0 });
    mkdirSync(dirname(target), { recursive: true });
    // A write that fails must not leave a file that the next build accepts.
    const partial = `${target}.partial`;
    writeFileSync(
      partial,
      zlib.zstdCompressSync(tar, {
        params: { [zlib.constants.ZSTD_c_compressionLevel]: 19 },
      }),
    );
    renameSync(partial, target);
    console.log(`Wrote ${target} (${Object.keys(files).length} files).`);
  } finally {
    rmSync(work, { recursive: true, force: true });
  }
}
