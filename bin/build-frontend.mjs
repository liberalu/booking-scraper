import { build, transform } from "esbuild";
import { mkdir, readFile, readdir, rm, writeFile } from "node:fs/promises";
import path from "node:path";

const source = path.resolve("public/static/hifi");
const output = path.resolve("public/build/hifi");
// The files are plain scripts that share globals, so they are transformed one by one, not bundled.
const compile = async (code, filename) =>
    (
        await transform(code, {
            loader: "jsx",
            minify: true,
            charset: "utf8",
            target: "es2022",
            sourcefile: filename,
        })
    ).code;

await rm(output, { recursive: true, force: true });
await mkdir(path.join(output, "vendor"), { recursive: true });

for (const filename of await readdir(source)) {
    if (!filename.endsWith(".jsx")) continue;
    const code = await readFile(path.join(source, filename), "utf8");
    await writeFile(
        path.join(output, filename.replace(/\.jsx$/, ".js")),
        await compile(code, filename),
    );
}

// React 19 ships no browser build, so the two globals the dashboard uses are bundled here.
await build({
    stdin: {
        contents: `
            import * as React from "react";
            import { createRoot } from "react-dom/client";
            globalThis.React = React;
            globalThis.ReactDOM = { createRoot };
        `,
        resolveDir: process.cwd(),
    },
    bundle: true,
    minify: true,
    target: "es2022",
    define: { "process.env.NODE_ENV": '"production"' },
    outfile: path.join(output, "vendor/react.js"),
});

const html = await readFile(path.join(source, "index.html"), "utf8");
const [, app] = html.match(/<script type="text\/jsx">([\s\S]*?)<\/script>/);
const compiled = await compile(app, "inline-app.jsx");
await writeFile(
    path.join(output, "index.html"),
    html.replace(
        /<script type="text\/jsx">[\s\S]*?<\/script>/,
        () => `<script>${compiled}</script>`,
    ),
);
