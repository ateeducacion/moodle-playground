/**
 * Download the ICU data PHP's intl extension needs, and return something
 * @php-wasm/web can pass to fetch() to read it.
 *
 * The file (~30 MB) is over the 25 MB limit for deployed assets, so it comes
 * from public CDNs. esbuild.worker.mjs puts this call where @php-wasm/web
 * imports the file. The result is a blob: URL, so that second fetch does not
 * depend on the network and later boots reuse the download.
 *
 * Never rejects: the module that awaits this is evaluated once per worker, but a
 * failed boot is retried in the same worker, and a rejection would make every
 * retry fail. If all downloads fail it returns a request for the first URL,
 * which @php-wasm/web sends (and reports, if it fails) on each boot.
 *
 * @param {string[]} urls The same file on each CDN, in order of preference.
 * @param {{ integrity: string }} options Hash of the file, in the format of
 *   fetch()'s `integrity` option. A download that does not match is discarded.
 * @returns {Promise<string | Request>}
 */
export async function loadIcuData(
  urls,
  { integrity, fetchImpl = fetch, retryDelayMs = 1000 },
) {
  for (let round = 0; round < 2; round++) {
    if (round > 0) {
      await new Promise((resolve) => setTimeout(resolve, retryDelayMs));
    }
    for (const url of urls) {
      let data;
      try {
        const response = await fetchImpl(url, { integrity });
        if (!response.ok) throw new Error(`HTTP ${response.status}`);
        // Firefox reports a connection dropped halfway here, not in fetch().
        data = await response.arrayBuffer();
      } catch (error) {
        console.warn(
          `[playground] ICU data download failed: ${url} (${error.message})`,
        );
        continue;
      }
      // With no room left for blobs, Chromium creates the Blob but cannot read
      // it. The URL works, so let @php-wasm/web fetch it.
      try {
        const blob = new Blob([data]);
        await blob.slice(0, 1).arrayBuffer();
        return URL.createObjectURL(blob);
      } catch {
        return new Request(url, { integrity });
      }
    }
  }
  return new Request(urls[0], { integrity });
}
