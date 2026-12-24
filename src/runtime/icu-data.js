/**
 * Download the ICU data PHP's intl extension needs, and return something
 * @php-wasm/web can pass to fetch() to read it.
 *
 * The file (~30 MB) is over the 25 MB limit for deployed assets, so it comes
 * from public CDNs. esbuild.worker.mjs puts this call where @php-wasm/web
 * imports the file. The result is a blob: URL, so that second fetch cannot fail
 * and later boots reuse the download.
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
      try {
        const response = await fetchImpl(url, { integrity });
        if (!response.ok) throw new Error(`HTTP ${response.status}`);
        return URL.createObjectURL(await response.blob());
      } catch (error) {
        console.warn(
          `[playground] ICU data download failed: ${url} (${error.message})`,
        );
      }
    }
  }
  return new Request(urls[0], { integrity });
}
