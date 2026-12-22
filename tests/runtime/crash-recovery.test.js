import assert from "node:assert/strict";
import { describe, it } from "node:test";
import {
  createSnapshotManager,
  isFatalWasmError,
  isSafeToReplay,
  readRuntimeHeapBytes,
  requestPathname,
} from "../../src/runtime/crash-recovery.js";
import { formatErrorDetail } from "../../src/shared/protocol.js";

describe("isFatalWasmError", () => {
  it("returns false for null/undefined", () => {
    assert.strictEqual(isFatalWasmError(null), false);
    assert.strictEqual(isFatalWasmError(undefined), false);
    assert.strictEqual(isFatalWasmError(false), false);
    assert.strictEqual(isFatalWasmError(0), false);
  });

  it("detects 'memory access out of bounds'", () => {
    const error = new Error("RuntimeError: memory access out of bounds");
    assert.strictEqual(isFatalWasmError(error), true);
  });

  it("detects 'unreachable'", () => {
    const error = new Error("unreachable executed");
    assert.strictEqual(isFatalWasmError(error), true);
  });

  it("detects WebAssembly.RuntimeError instances", () => {
    const error = new WebAssembly.RuntimeError("test");
    assert.strictEqual(isFatalWasmError(error), true);
  });

  it("detects generic RuntimeError in message", () => {
    const error = new Error("Caught a RuntimeError from WASM");
    assert.strictEqual(isFatalWasmError(error), true);
  });

  it("detects a stack overflow, but not one quoted in PHP output", () => {
    for (const message of [
      "Maximum call stack size exceeded",
      "too much recursion",
    ]) {
      assert.strictEqual(isFatalWasmError(new RangeError(message)), true);
      assert.strictEqual(
        isFatalWasmError(
          new Error(`PHP.run() failed with exit code 255.\n${message}`),
        ),
        false,
      );
    }
  });

  it("detects 'No file descriptors available'", () => {
    const error = new Error(
      "Failed to open stream: No file descriptors available",
    );
    assert.strictEqual(isFatalWasmError(error), true);
  });

  it("detects 'Failed opening required'", () => {
    const error = new Error(
      "Failed opening required '/internal/shared/auto_prepend_file.php'",
    );
    assert.strictEqual(isFatalWasmError(error), true);
  });

  it("does NOT flag normal PHP errors", () => {
    const error = new Error("Call to undefined function foo()");
    assert.strictEqual(isFatalWasmError(error), false);
  });

  it("does NOT flag HTTP errors", () => {
    const error = new Error("404 Not Found");
    assert.strictEqual(isFatalWasmError(error), false);
  });

  it("does NOT flag network errors", () => {
    const error = new TypeError("Failed to fetch");
    assert.strictEqual(isFatalWasmError(error), false);
  });

  it("handles string errors", () => {
    assert.strictEqual(isFatalWasmError("memory access out of bounds"), true);
    assert.strictEqual(isFatalWasmError("normal error"), false);
  });
});

describe("isSafeToReplay", () => {
  it("allows GET requests", () => {
    assert.strictEqual(isSafeToReplay({ method: "GET", url: "/" }), true);
  });

  it("allows HEAD requests", () => {
    assert.strictEqual(isSafeToReplay({ method: "HEAD", url: "/" }), true);
  });

  it("allows lowercase GET", () => {
    assert.strictEqual(isSafeToReplay({ method: "get", url: "/" }), true);
  });

  it("rejects POST requests", () => {
    assert.strictEqual(
      isSafeToReplay({ method: "POST", url: "/form", body: "data" }),
      false,
    );
  });

  it("rejects PUT requests", () => {
    assert.strictEqual(isSafeToReplay({ method: "PUT", url: "/api" }), false);
  });

  it("rejects DELETE requests", () => {
    assert.strictEqual(
      isSafeToReplay({ method: "DELETE", url: "/api/1" }),
      false,
    );
  });

  it("rejects PATCH requests", () => {
    assert.strictEqual(
      isSafeToReplay({ method: "PATCH", url: "/api/1" }),
      false,
    );
  });

  it("defaults to GET when method is missing", () => {
    assert.strictEqual(isSafeToReplay({}), true);
    assert.strictEqual(isSafeToReplay(null), true);
    assert.strictEqual(isSafeToReplay(undefined), true);
  });
});

// --- Integration-style tests for crash recovery behavior ---
// These simulate the request handler flow without the real PHP runtime.

describe("crash recovery request handler", () => {
  /**
   * Minimal simulation of the php-worker request handling flow.
   * This replicates the retry logic from installBridgeListener()
   * using the same isFatalWasmError / isSafeToReplay / resetRuntime
   * decision points, but with injectable runtime behavior.
   *
   * Only reactive restarts are performed (no preventive rotation).
   * An anti-loop guard prevents restarts if fewer than
   * MIN_REQUESTS_BEFORE_RESTART requests have been processed.
   */
  function createMockWorker() {
    // MAX_REACTIVE is lower than the real MAX_REACTIVE_RESTARTS (20) so
    // tests can exhaust the budget quickly.  MIN_REQUESTS_BEFORE_RESTART
    // matches the real constant.
    const MAX_REACTIVE = 5;
    const MIN_REQUESTS_BEFORE_RESTART = 10;
    let reactiveRestartCount = 0;
    let requestCount = 0;
    let runtimeBootCount = 0;
    const messages = [];

    // Simulate runtime state — will crash if configured
    let crashOnRequest = false;
    let crashOnBootstrap = false;
    let crashOnRetry = false;

    // Like the worker: null when restarted, else why it was declined.
    function resetRuntime(reason) {
      if (reactiveRestartCount >= MAX_REACTIVE) {
        messages.push({
          kind: "error",
          detail: `restart limit reached: ${reason}`,
        });
        return "Runtime restart limit reached.";
      }
      if (requestCount < MIN_REQUESTS_BEFORE_RESTART) {
        messages.push({
          kind: "error",
          detail: `crash after only ${requestCount} requests, not restarting: ${reason}`,
        });
        return `Runtime crashed after only ${requestCount} request(s).`;
      }
      reactiveRestartCount += 1;
      requestCount = 0;
      messages.push({
        kind: "progress",
        detail: `restarting: ${reason}`,
      });
      return null;
    }

    async function getRuntimeState() {
      runtimeBootCount += 1;
      if (crashOnBootstrap) {
        crashOnBootstrap = false; // Only crash once by default
        // In the real code, the bootstrap catch block clears
        // runtimeStatePromise so the next call builds a fresh runtime.
        // This mock doesn't cache promises, so no clearing is needed.
        throw new Error("RuntimeError: memory access out of bounds");
      }
      return {
        php: {
          async request(req) {
            if (crashOnRequest) {
              crashOnRequest = false; // Only crash once by default
              throw new Error("RuntimeError: memory access out of bounds");
            }
            if (crashOnRetry) {
              throw new Error("RuntimeError: memory access out of bounds");
            }
            return new Response(`OK: ${req.method} ${req.url}`, {
              status: 200,
            });
          },
        },
      };
    }

    async function handleRequest(serializedRequest, isRetry = false) {
      requestCount += 1;
      try {
        const state = await getRuntimeState();
        const response = await state.php.request(
          new Request(serializedRequest.url, {
            method: serializedRequest.method || "GET",
          }),
        );
        return {
          status: response.status,
          body: await response.text(),
          retried: isRetry,
        };
      } catch (error) {
        if (!isFatalWasmError(error)) {
          return {
            status: 500,
            body: formatErrorDetail(error),
            retried: isRetry,
          };
        }

        const declined = resetRuntime(`fatal WASM error: ${error.message}`);
        const didReset = declined === null;

        if (isRetry || !isSafeToReplay(serializedRequest) || !didReset) {
          const message = isRetry
            ? "Runtime crashed again on retry."
            : declined
              ? declined
              : "Non-idempotent request was not retried.";
          return { status: 503, body: message, retried: isRetry };
        }

        // Auto-retry on fresh runtime
        try {
          const freshState = await getRuntimeState();
          const retryResponse = await freshState.php.request(
            new Request(serializedRequest.url, {
              method: serializedRequest.method || "GET",
            }),
          );
          return {
            status: retryResponse.status,
            body: await retryResponse.text(),
            retried: true,
          };
        } catch (retryError) {
          if (isFatalWasmError(retryError)) {
            resetRuntime(`fatal on retry: ${retryError.message}`);
          }
          return {
            status: 503,
            body: "Runtime crashed again on retry.",
            retried: true,
          };
        }
      }
    }

    return {
      handleRequest,
      resetRuntime,
      get reactiveRestartCount() {
        return reactiveRestartCount;
      },
      get requestCount() {
        return requestCount;
      },
      get runtimeBootCount() {
        return runtimeBootCount;
      },
      get messages() {
        return messages;
      },
      setCrashOnRequest(val) {
        crashOnRequest = val;
      },
      setCrashOnBootstrap(val) {
        crashOnBootstrap = val;
      },
      setCrashOnRetry(val) {
        crashOnRetry = val;
      },
      /** Simulate processing N requests to pass the anti-loop guard. */
      simulateRequests(n) {
        requestCount += n;
      },
    };
  }

  it("succeeds on normal GET request without retry", async () => {
    const worker = createMockWorker();
    const result = await worker.handleRequest({
      method: "GET",
      url: "http://localhost/page",
    });
    assert.strictEqual(result.status, 200);
    assert.strictEqual(result.retried, false);
    assert.strictEqual(worker.reactiveRestartCount, 0);
  });

  it("auto-retries a failed GET request on fatal WASM error", async () => {
    const worker = createMockWorker();
    worker.simulateRequests(15); // Pass anti-loop guard
    worker.setCrashOnRequest(true); // Crash once, then succeed
    const result = await worker.handleRequest({
      method: "GET",
      url: "http://localhost/page",
    });
    assert.strictEqual(result.status, 200);
    assert.strictEqual(result.retried, true);
    assert.strictEqual(worker.reactiveRestartCount, 1);
    // Two boots: first crash, then fresh runtime
    assert.strictEqual(worker.runtimeBootCount, 2);
  });

  it("does NOT retry if the request is already a retry", async () => {
    const worker = createMockWorker();
    worker.simulateRequests(15);
    worker.setCrashOnRequest(true);
    const result = await worker.handleRequest(
      { method: "GET", url: "http://localhost/page" },
      true,
    );
    assert.strictEqual(result.status, 503);
    assert.ok(result.body.includes("crashed again on retry"));
    assert.strictEqual(result.retried, true);
    assert.strictEqual(worker.reactiveRestartCount, 1);
  });

  it("does NOT auto-retry POST requests", async () => {
    const worker = createMockWorker();
    worker.simulateRequests(15);
    worker.setCrashOnRequest(true);
    const result = await worker.handleRequest({
      method: "POST",
      url: "http://localhost/form",
      body: "data",
    });
    assert.strictEqual(result.status, 503);
    assert.ok(result.body.includes("Non-idempotent"));
    assert.strictEqual(worker.reactiveRestartCount, 1);
  });

  it("does NOT auto-retry PUT requests", async () => {
    const worker = createMockWorker();
    worker.simulateRequests(15);
    worker.setCrashOnRequest(true);
    const result = await worker.handleRequest({
      method: "PUT",
      url: "http://localhost/api/1",
    });
    assert.strictEqual(result.status, 503);
    assert.ok(result.body.includes("Non-idempotent"));
  });

  it("handles crash on retry gracefully (no infinite loop)", async () => {
    const worker = createMockWorker();
    worker.simulateRequests(15);
    worker.setCrashOnRetry(true); // Every request crashes
    const result = await worker.handleRequest({
      method: "GET",
      url: "http://localhost/page",
    });
    // First crash triggers retry, retry also crashes — returns failure
    assert.strictEqual(result.status, 503);
    assert.ok(result.body.includes("crashed again on retry"));
    assert.strictEqual(result.retried, true);
    // Only one restart: the retry crash's resetRuntime is blocked by the
    // anti-loop guard (requestCount was reset to 0 after the first restart).
    assert.strictEqual(worker.reactiveRestartCount, 1);
  });

  it("respects reactive restart limit", async () => {
    const worker = createMockWorker();
    // Exhaust the reactive restart limit (MAX_REACTIVE = 5)
    worker.simulateRequests(15);
    worker.resetRuntime("test 1");
    worker.simulateRequests(15);
    worker.resetRuntime("test 2");
    worker.simulateRequests(15);
    worker.resetRuntime("test 3");
    worker.simulateRequests(15);
    worker.resetRuntime("test 4");
    worker.simulateRequests(15);
    worker.resetRuntime("test 5");
    assert.strictEqual(worker.reactiveRestartCount, 5);

    worker.simulateRequests(15);
    worker.setCrashOnRequest(true);
    const result = await worker.handleRequest({
      method: "GET",
      url: "http://localhost/page",
    });
    // resetRuntime returns false, so no retry
    assert.strictEqual(result.status, 503);
    assert.ok(result.body.includes("restart limit"));
    assert.strictEqual(worker.reactiveRestartCount, 5); // Not incremented
  });

  it("non-fatal errors do NOT trigger runtime rotation", () => {
    const worker = createMockWorker();
    const nonFatalError = new Error("Call to undefined function foo()");

    // Non-fatal errors should not be detected as WASM crashes
    assert.strictEqual(isFatalWasmError(nonFatalError), false);
    assert.strictEqual(worker.reactiveRestartCount, 0);
  });

  it("handles bootstrap crash with recovery", async () => {
    const worker = createMockWorker();
    worker.simulateRequests(15);
    worker.setCrashOnBootstrap(true); // First boot crashes
    const result = await worker.handleRequest({
      method: "GET",
      url: "http://localhost/admin/index.php",
    });
    // Bootstrap crash → resetRuntime → retry → fresh boot succeeds
    assert.strictEqual(result.status, 200);
    assert.strictEqual(result.retried, true);
    assert.strictEqual(worker.reactiveRestartCount, 1);
    // Two boots: crashed bootstrap + successful retry
    assert.strictEqual(worker.runtimeBootCount, 2);
  });

  it("returns failure page when bootstrap crashes on retry too", async () => {
    const worker = createMockWorker();
    worker.simulateRequests(15);
    // Use setCrashOnRetry to simulate persistent runtime failure
    worker.setCrashOnRetry(true);
    worker.setCrashOnBootstrap(false);
    worker.setCrashOnRequest(true); // First request crashes

    const result = await worker.handleRequest({
      method: "GET",
      url: "http://localhost/page",
    });
    assert.strictEqual(result.status, 503);
    assert.ok(result.body.includes("crashed again on retry"));
  });

  it("auto-retries HEAD requests (idempotent)", async () => {
    const worker = createMockWorker();
    worker.simulateRequests(15);
    worker.setCrashOnRequest(true);
    const result = await worker.handleRequest({
      method: "HEAD",
      url: "http://localhost/page",
    });
    assert.strictEqual(result.status, 200);
    assert.strictEqual(result.retried, true);
    assert.strictEqual(worker.reactiveRestartCount, 1);
  });

  it("does NOT restart if fewer than MIN_REQUESTS_BEFORE_RESTART processed (anti-loop guard)", async () => {
    const worker = createMockWorker();
    // Only 3 requests processed — well below the minimum of 10
    worker.simulateRequests(3);
    worker.setCrashOnRequest(true);
    const result = await worker.handleRequest({
      method: "GET",
      url: "http://localhost/page",
    });
    // resetRuntime returns false due to anti-loop guard, no retry
    assert.strictEqual(result.status, 503);
    assert.strictEqual(worker.reactiveRestartCount, 0); // Not incremented
    // Message should mention the guard, not the restart limit
    assert.ok(worker.messages.some((m) => m.detail.includes("not restarting")));
    assert.match(result.body, /crashed after only 4 request/);
  });

  it("restarts normally once MIN_REQUESTS_BEFORE_RESTART is reached", async () => {
    const worker = createMockWorker();
    worker.simulateRequests(10); // Exactly at the threshold
    worker.setCrashOnRequest(true);
    const result = await worker.handleRequest({
      method: "GET",
      url: "http://localhost/page",
    });
    // Should recover: guard passes, retry succeeds
    assert.strictEqual(result.status, 200);
    assert.strictEqual(result.retried, true);
    assert.strictEqual(worker.reactiveRestartCount, 1);
  });
});

// --- Snapshot manager tests ---

describe("createSnapshotManager", () => {
  function createMockPostShell() {
    const messages = [];
    return {
      postShell: (msg) => messages.push(msg),
      messages,
    };
  }

  it("returns an object with the expected API", () => {
    const { postShell } = createMockPostShell();
    const sm = createSnapshotManager({ postShell });
    assert.strictEqual(typeof sm.hydrate, "function");
    assert.strictEqual(typeof sm.restore, "function");
    assert.strictEqual(typeof sm.clear, "function");
    assert.strictEqual(typeof sm.hasPendingRestore, "boolean");
  });

  it("starts with no pending restore", () => {
    const { postShell } = createMockPostShell();
    const sm = createSnapshotManager({ postShell });
    assert.strictEqual(sm.hasPendingRestore, false);
  });

  it("restore() returns not-restored when no snapshot is saved", async () => {
    const { postShell } = createMockPostShell();
    const sm = createSnapshotManager({ postShell });
    const result = await sm.restore({});
    assert.strictEqual(result.restored, false);
  });

  it("clear() is safe to call without a snapshot", () => {
    const { postShell } = createMockPostShell();
    const sm = createSnapshotManager({ postShell });
    sm.clear();
    assert.strictEqual(sm.hasPendingRestore, false);
  });

  it("hydrate() handles read errors gracefully", async () => {
    const { postShell, messages } = createMockPostShell();
    const sm = createSnapshotManager({ postShell });
    const mockPhp = {
      _php: {
        readFileAsBuffer: () => {
          throw new Error("FS error");
        },
      },
    };
    await sm.hydrate(mockPhp, "/persist/test.sq3.php");
    assert.strictEqual(sm.hasPendingRestore, false);
    assert.ok(messages.some((m) => m.detail?.includes("failed to read DB")));
  });

  it("hydrate() saves snapshot when read succeeds", async () => {
    const { postShell, messages } = createMockPostShell();
    const sm = createSnapshotManager({ postShell });
    const fakeData = new Uint8Array([1, 2, 3, 4]);
    const mockPhp = {
      _php: {
        readFileAsBuffer: () => fakeData.buffer,
      },
    };
    await sm.hydrate(mockPhp, "/persist/test.sq3.php");
    assert.strictEqual(sm.hasPendingRestore, true);
    assert.ok(messages.some((m) => m.detail?.includes("saved DB")));
  });
});

// Sentry 147391586: "PHP.run() failed with exit code 255" with empty stdout
// and stderr gave no clue which page failed; the path now travels with it.
describe("requestPathname", () => {
  it("returns only the path, without query or fragment", () => {
    assert.strictEqual(
      requestPathname({
        url: "http://localhost/local/x/index.php?id=3&sesskey=s#a",
      }),
      "/local/x/index.php",
    );
  });

  it("falls back to / for a missing or unparsable URL", () => {
    assert.strictEqual(requestPathname(undefined), "/");
    assert.strictEqual(requestPathname({ url: "http://[" }), "/");
  });
});

describe("readRuntimeHeapBytes", () => {
  it("reads the WASM linear memory size off the Emscripten module", async () => {
    const php = { binary: { HEAPU8: new Uint8Array(64 * 1024) } };
    assert.strictEqual(await readRuntimeHeapBytes(php), 64 * 1024);
  });

  it("awaits a module that is still a promise", async () => {
    const php = {
      binary: Promise.resolve({ HEAPU8: new Uint8Array(1024) }),
    };
    assert.strictEqual(await readRuntimeHeapBytes(php), 1024);
  });

  it("returns null instead of throwing when the heap is unreachable", async () => {
    assert.strictEqual(await readRuntimeHeapBytes(null), null);
    assert.strictEqual(await readRuntimeHeapBytes({}), null);
    assert.strictEqual(await readRuntimeHeapBytes({ binary: {} }), null);
    assert.strictEqual(
      await readRuntimeHeapBytes({
        get binary() {
          throw new Error("corrupted linear memory");
        },
      }),
      null,
    );
  });
});
