import { once } from "node:events";
import { setTimeout as sleep } from "node:timers/promises";
import { chromium, errors } from "playwright-core";

const [
    rootsArg,
    maxPagesArg,
    delayArg,
    timeoutArg,
    concurrencyArg,
    retriesArg,
] = process.argv.slice(2);
const roots = JSON.parse(rootsArg).map((value) => new URL(value));
const origin = roots[0].origin;
const maxPages = Number(maxPagesArg);
const delay = Number(delayArg);
const timeout = Number(timeoutArg);
const concurrency = maxPages > 0 ? 1 : Number(concurrencyArg);
const retries = Number(retriesArg);
const executablePath = process.env.PATOGUPIRKTI_CHROMIUM_PATH;
const browser = await chromium.launch({
    ...(executablePath ? { executablePath } : { channel: "chrome" }),
    headless: false,
    chromiumSandbox: true,
});

const queue = [...roots];
const queued = new Set(roots.map((root) => root.href));
const visited = new Set();
let nextJob = 0;
let nextNavigationAt = 0;
let limitReached = false;
let failed = false;

function categoryLink(href, allowPage) {
    let url;
    let path;
    try {
        url = new URL(href, origin);
        path = decodeURIComponent(url.pathname);
    } catch (error) {
        if (error instanceof TypeError || error instanceof URIError)
            return null;
        throw error;
    }
    const inScope = roots.some(
        (root) =>
            path === root.pathname || path.startsWith(`${root.pathname}/`),
    );
    if (
        url.origin !== origin ||
        url.username ||
        url.password ||
        !inScope ||
        !/^\/[\p{L}\p{N}-]+(?:\/[\p{L}\p{N}-]+)*$/u.test(path) ||
        (!allowPage && url.search)
    ) {
        return null;
    }
    url.hash = "";
    return url;
}

async function writeRecord(record) {
    if (!process.stdout.write(`${JSON.stringify(record)}\n`)) {
        await once(process.stdout, "drain");
    }
}

async function navigate(page, url) {
    for (let attempt = 0; ; attempt++) {
        const startsAt = Math.max(nextNavigationAt, Date.now());
        nextNavigationAt = startsAt + delay;
        if (startsAt > Date.now()) await sleep(startsAt - Date.now());
        if (failed) throw new Error("Category crawl stopped");

        let response;
        try {
            response = await page.goto(url.href, {
                waitUntil: "domcontentloaded",
                timeout,
            });
        } catch (error) {
            if (!(error instanceof errors.TimeoutError) || attempt >= retries) {
                throw error;
            }
            console.error(
                `Retrying category navigation after timeout: ${url.href}`,
            );
            continue;
        }
        const status = response?.status();
        const title = await page.title();
        const challenge =
            response?.headers()["cf-mitigated"] === "challenge" ||
            /^(Attention Required|Just a moment)/i.test(title);
        if (!challenge && status === 200) return;
        if (!challenge && status >= 500 && attempt < retries) {
            console.error(`Retrying HTTP ${status}: ${url.href}`);
            continue;
        }
        throw new Error(
            `Browser navigation returned HTTP ${status ?? "unknown"} (${title}): ${url.href}`,
        );
    }
}

async function selectLargerPage(page, category) {
    const largerPage = await page.evaluate(() => {
        if (!document.querySelector("a.page.next")) return null;
        const options = [
            ...document.querySelectorAll("select.js-toolbar-limit option"),
        ];
        return (
            options.find((option) => option.text.trim() === "45")?.value ?? null
        );
    });
    const limitUrl =
        largerPage === null ? null : categoryLink(largerPage, true);
    if (
        limitUrl?.pathname === category.pathname &&
        limitUrl.href !== page.url()
    ) {
        await navigate(page, limitUrl);
    }
}

function enqueueCategories(hrefs) {
    for (const href of hrefs) {
        const link = categoryLink(href, false);
        if (link !== null && !queued.has(link.href)) {
            queued.add(link.href);
            queue.push(link);
        }
    }
}

async function crawlCategory(page, category) {
    let next = category;
    let pageNumber = 1;
    while (next !== null && !failed) {
        if (maxPages > 0 && visited.size >= maxPages) {
            limitReached = true;
            return;
        }
        if (visited.has(next.href)) {
            throw new Error(`Repeated category page: ${next.href}`);
        }

        await navigate(page, next);
        const arrived = new URL(page.url());
        if (
            pageNumber === 1 &&
            !roots.some((root) => root.href === category.href) &&
            arrived.origin === origin &&
            arrived.pathname.startsWith("/knyga/")
        ) {
            console.error(
                `Skipping category link redirected to a product: ${category.href}`,
            );
            return;
        }
        if (
            pageNumber === 1 &&
            arrived.pathname === category.pathname &&
            arrived.origin === origin
        ) {
            await selectLargerPage(page, category);
        }
        const actual = categoryLink(page.url(), true);
        if (
            actual === null ||
            actual.pathname !== category.pathname ||
            Number(actual.searchParams.get("p") ?? 1) !== pageNumber
        ) {
            throw new Error(
                `Unexpected category page after navigating to ${next.href}: ${page.url()}`,
            );
        }

        const listing = await page.evaluate((firstPage) => {
            const catalog = document.querySelector(
                ".category-products-wrapper",
            );
            const scope = catalog ?? document;
            return {
                categories: firstPage
                    ? [...document.links].map((link) => link.href)
                    : [],
                next: document.querySelector("a.page.next")?.href ?? null,
                cards: scope.querySelectorAll("div.product").length,
                empty: /nėra prekių|prekių nėra|neradome prekių|prekių nerasta|no products/i.test(
                    document.body.innerText,
                ),
                html: catalog?.outerHTML ?? document.documentElement.outerHTML,
            };
        }, pageNumber === 1);
        if (listing.cards === 0 && !listing.empty) {
            throw new Error(`Category listing was missing: ${page.url()}`);
        }
        enqueueCategories(listing.categories);
        const following =
            listing.next === null ? null : categoryLink(listing.next, true);
        if (
            listing.next !== null &&
            (following === null ||
                following.pathname !== category.pathname ||
                Number(following.searchParams.get("p")) !== pageNumber + 1)
        ) {
            throw new Error(
                `Invalid next-page link on ${actual.href}: ${listing.next}`,
            );
        }

        visited.add(next.href);
        await writeRecord({
            url: actual.href,
            html: listing.html,
            cards: listing.cards,
        });
        next = following;
        pageNumber++;
    }
}

try {
    await Promise.all(
        Array.from({ length: concurrency }, async () => {
            const page = await browser.newPage();
            try {
                while (!failed && !limitReached && nextJob < queue.length) {
                    const category = queue[nextJob++];
                    await crawlCategory(page, category);
                }
            } catch (error) {
                failed = true;
                throw error;
            }
        }),
    );
    await writeRecord({ complete: !limitReached });
} catch (error) {
    console.error(error instanceof Error ? error.message : String(error));
    process.exitCode = 1;
} finally {
    await browser.close();
}
