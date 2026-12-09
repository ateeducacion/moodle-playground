import assert from "node:assert/strict";
import { describe, it } from "node:test";
import { getStepHandler } from "../../src/blueprint/steps/index.js";

// A captured-call PHP mock that records every php.run() body and writeFile path.
function createPhpMock(runResult = { text: '{"ok":true}', errors: "" }) {
  const runs = [];
  const writes = [];
  return {
    runs,
    writes,
    php: {
      async run(code) {
        runs.push(code);
        return runResult;
      },
      async writeFile(path, data) {
        writes.push({ path, data });
      },
    },
  };
}

// A minimal ResourceRegistry stub returning fixed bytes for any reference.
function createResources(bytes = new Uint8Array([1, 2, 3])) {
  return {
    async resolve() {
      return bytes;
    },
  };
}

describe("setConfigFile / setConfigFiles steps", () => {
  it("registers both steps", () => {
    assert.strictEqual(typeof getStepHandler("setConfigFile"), "function");
    assert.strictEqual(typeof getStepHandler("setConfigFiles"), "function");
  });

  describe("setConfigFile", () => {
    const handler = getStepHandler("setConfigFile");

    function validStep(overrides = {}) {
      return {
        plugin: "theme_adaptable",
        name: "logo",
        filename: "logo.png",
        data: { url: "https://example.com/logo.png" },
        ...overrides,
      };
    }

    it("throws without plugin", async () => {
      await assert.rejects(
        () => handler(validStep({ plugin: undefined }), { php: {} }),
        /plugin/,
      );
    });

    it("throws without name", async () => {
      await assert.rejects(
        () => handler(validStep({ name: undefined }), { php: {} }),
        /name/,
      );
    });

    it("throws without filename", async () => {
      await assert.rejects(
        () => handler(validStep({ filename: undefined }), { php: {} }),
        /filename/,
      );
    });

    it("throws without data", async () => {
      await assert.rejects(
        () => handler(validStep({ data: undefined }), { php: {} }),
        /data/,
      );
    });

    it("resolves the file to a temp path and runs the generated PHP", async () => {
      const { php, runs, writes } = createPhpMock();
      await handler(validStep(), { php, resources: createResources() });
      assert.strictEqual(writes.length, 1);
      assert.ok(writes[0].path.startsWith("/tmp/blueprint-configfile-"));
      assert.strictEqual(runs.length, 1);
      assert.ok(runs[0].includes("context_system::instance()"));
      assert.ok(runs[0].includes("$component = 'theme_adaptable';"));
      // filearea defaults to the setting name
      assert.ok(runs[0].includes("$filearea = 'logo';"));
      assert.ok(
        runs[0].includes(
          "set_config('logo', $filepath . $filename, $component)",
        ),
      );
    });

    it("uses an explicit filearea override", async () => {
      const { php, runs } = createPhpMock();
      await handler(validStep({ filearea: "banner" }), {
        php,
        resources: createResources(),
      });
      assert.ok(runs[0].includes("$filearea = 'banner';"));
    });

    it("omits set_config when setConfigValue is false", async () => {
      const { php, runs } = createPhpMock();
      await handler(validStep({ setConfigValue: false }), {
        php,
        resources: createResources(),
      });
      assert.ok(!runs[0].includes("set_config("));
    });

    it("adds cache purge calls when purgeCaches is true", async () => {
      const { php, runs } = createPhpMock();
      await handler(validStep({ purgeCaches: true }), {
        php,
        resources: createResources(),
      });
      assert.ok(runs[0].includes("purge_all_caches()"));
    });

    it("surfaces a PHP failure as a thrown error", async () => {
      const { php } = createPhpMock({
        text: '{"ok":false,"error":"boom"}',
        errors: "",
      });
      await assert.rejects(
        () => handler(validStep(), { php, resources: createResources() }),
        { message: "setConfigFile 'logo' failed: boom" },
      );
    });

    it("rejects empty and null data", async () => {
      for (const data of ["", null]) {
        await assert.rejects(
          () => handler(validStep({ data }), { php: {} }),
          /'data' is required/,
        );
      }
    });

    it("reports the start of the output when PHP fails without an error field", async () => {
      const { php } = createPhpMock({ text: `{"ok":false}${"x".repeat(300)}` });
      await assert.rejects(
        () => handler(validStep(), { php, resources: createResources() }),
        {
          message: `setConfigFile 'logo' failed: {"ok":false}${"x".repeat(188)}`,
        },
      );
    });

    it("tolerates a PHP result without text", async () => {
      for (const runResult of [undefined, {}]) {
        const { php } = createPhpMock(runResult);
        await handler(validStep(), { php, resources: createResources() });
      }
    });

    it("replaces the area and keeps caches by default", async () => {
      const { php, runs } = createPhpMock();
      await handler(validStep(), { php, resources: createResources() });
      assert.ok(runs[0].includes("$fs->delete_area_files("));
      assert.ok(!runs[0].includes("purge_all_caches()"));
      assert.ok(runs[0].includes("$itemid = 0;"));
      assert.ok(runs[0].includes("$filepath = '/';"));
      assert.ok(runs[0].includes("'userid'    => ($admin ? $admin->id : 2),"));
      assert.ok(!runs[0].includes("'author'"));
    });

    it("passes explicit area and file metadata to PHP", async () => {
      const { php, runs } = createPhpMock();
      await handler(
        validStep({
          replace: false,
          itemid: 5,
          filepath: "/img/",
          author: "Ana",
          license: "cc",
          source: "web",
          userid: 7,
        }),
        { php, resources: createResources() },
      );
      assert.ok(!runs[0].includes("delete_area_files"));
      assert.ok(runs[0].includes("$itemid = 5;"));
      assert.ok(runs[0].includes("$filepath = '/img/';"));
      assert.ok(runs[0].includes("'userid'    => 7,"));
      assert.ok(runs[0].includes("'author'    => 'Ana',"));
      assert.ok(runs[0].includes("'license'   => 'cc',"));
      assert.ok(runs[0].includes("'source'    => 'web',"));
    });
  });

  describe("setConfigFiles", () => {
    const handler = getStepHandler("setConfigFiles");

    function validStep(overrides = {}) {
      return {
        plugin: "theme_adaptable",
        name: "adaptablemarkettingimages",
        files: [
          { filename: "m1.jpg", data: { url: "https://example.com/m1.jpg" } },
          { filename: "m2.jpg", data: { url: "https://example.com/m2.jpg" } },
        ],
        ...overrides,
      };
    }

    it("throws without plugin", async () => {
      await assert.rejects(
        () => handler(validStep({ plugin: undefined }), { php: {} }),
        /plugin/,
      );
    });

    it("throws without name", async () => {
      await assert.rejects(
        () => handler(validStep({ name: undefined }), { php: {} }),
        /name/,
      );
    });

    it("throws on an empty files array", async () => {
      await assert.rejects(
        () => handler(validStep({ files: [] }), { php: {} }),
        /non-empty array/,
      );
    });

    it("throws when a file is missing filename", async () => {
      await assert.rejects(
        () =>
          handler(validStep({ files: [{ data: { url: "x" } }] }), { php: {} }),
        /filename/,
      );
    });

    it("throws when a file is missing data", async () => {
      await assert.rejects(
        () =>
          handler(validStep({ files: [{ filename: "m1.jpg" }] }), {
            php: {},
            resources: createResources(),
          }),
        /data/,
      );
    });

    it("writes one temp file per entry and stores them in one area", async () => {
      const { php, runs, writes } = createPhpMock();
      await handler(validStep(), { php, resources: createResources() });
      assert.strictEqual(writes.length, 2);
      assert.strictEqual(runs.length, 1);
      assert.ok(runs[0].includes("'filename'=>'m1.jpg'"));
      assert.ok(runs[0].includes("'filename'=>'m2.jpg'"));
      assert.ok(runs[0].includes("'count' => $stored"));
      // filearea defaults to the setting name
      assert.ok(runs[0].includes("$filearea = 'adaptablemarkettingimages';"));
    });

    it("uses area defaults: replace, set the config value, keep caches", async () => {
      const { php, runs } = createPhpMock();
      await handler(validStep(), { php, resources: createResources() });
      assert.ok(runs[0].includes("$fs->delete_area_files("));
      assert.ok(runs[0].includes("set_config('adaptablemarkettingimages'"));
      assert.ok(!runs[0].includes("purge_all_caches()"));
      assert.ok(runs[0].includes("$itemid = 0;"));
      assert.ok(runs[0].includes("'filename'=>'m1.jpg','filepath'=>'/'"));
      assert.ok(!runs[0].includes("'author'=>"));
    });

    it("applies area options and lets each file override the step metadata", async () => {
      const { php, runs } = createPhpMock();
      await handler(
        validStep({
          replace: false,
          setConfigValue: false,
          purgeCaches: true,
          itemid: 3,
          filepath: "/gallery/",
          author: "Ana",
          license: "cc",
          source: "web",
          userid: 7,
          files: [
            { filename: "m1.jpg", data: "@m1" },
            {
              filename: "m2.jpg",
              data: "@m2",
              filepath: "/hero/",
              author: "Bea",
              license: "pd",
              source: "cam",
              userid: 9,
            },
          ],
        }),
        { php, resources: createResources() },
      );
      const code = runs[0];
      assert.ok(!code.includes("delete_area_files"));
      assert.ok(!code.includes("set_config("));
      assert.ok(code.includes("purge_all_caches()"));
      assert.ok(code.includes("$itemid = 3;"));
      assert.ok(code.includes("'filename'=>'m1.jpg','filepath'=>'/gallery/',"));
      assert.ok(
        code.includes(
          "'userid'=>7,'author'=>'Ana','license'=>'cc','source'=>'web']",
        ),
      );
      assert.ok(code.includes("'filename'=>'m2.jpg','filepath'=>'/hero/',"));
      assert.ok(
        code.includes(
          "'userid'=>9,'author'=>'Bea','license'=>'pd','source'=>'cam']",
        ),
      );
    });

    it("rejects an entry with empty data and names the step on PHP failure", async () => {
      await assert.rejects(
        () =>
          handler(validStep({ files: [{ filename: "m1.jpg", data: "" }] }), {
            php: {},
          }),
        /files\[0\]: 'data' is required/,
      );
      const { php } = createPhpMock({ text: '{"ok":false,"error":"nope"}' });
      await assert.rejects(
        () => handler(validStep(), { php, resources: createResources() }),
        { message: "setConfigFiles 'adaptablemarkettingimages' failed: nope" },
      );
    });
  });
});
