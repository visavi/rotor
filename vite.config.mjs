import { build, defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import path from 'path';
import fs from 'fs';
import { createHash } from 'crypto';
import rtlcss from 'rtlcss';
import { compression } from 'vite-plugin-compression2';

// Собирает переводы для JS из resources/lang/{locale}/main.json
// в public/build/lang/{locale}-{hash}.js как window.translations = {...}
// и дописывает в manifest.json стабильный ключ lang/{locale}.js.
function langPlugin() {
    return {
        name: 'build-lang',
        closeBundle() {
            const outDir = path.resolve(import.meta.dirname, 'public/build/lang');
            fs.mkdirSync(outDir, { recursive: true });

            const manifestPath = path.resolve(import.meta.dirname, 'public/build/manifest.json');
            const manifest = JSON.parse(fs.readFileSync(manifestPath, 'utf-8'));

            for (const file of fs.globSync(path.resolve(import.meta.dirname, 'resources/lang/*/main.json'))) {
                const locale = path.basename(path.dirname(file));
                const json = fs.readFileSync(file, 'utf-8').trim();
                const hash = createHash('sha256').update(json).digest('hex').slice(0, 8);

                fs.writeFileSync(path.join(outDir, `${locale}-${hash}.js`), `window.translations = ${json}`);
                manifest[`lang/${locale}.js`] = { file: `lang/${locale}-${hash}.js` };
            }

            fs.writeFileSync(manifestPath, JSON.stringify(manifest, null, 4));
        },
    };
}

// Зеркальные стили для арабского и других языков с письмом справа налево.
// Вторая сборка тех же входов прогоняет стили через rtlcss, рядом с {name}-{hash}.css
// ложится {name}-{hash}.rtl.css. Он грузится вместо обычного (App\Support\Locale::rtlStyles),
// остальным языкам ничего не добавляет.
// Именно сборка, а не обработка готового css: минификация стирает директивы rtl:ignore
function rtlPlugin() {
    let config;

    // Fancybox зеркалит себя сам классом is-rtl, второй раз переворачивать нельзя
    const skipFancybox = {
        postcssPlugin: 'rtl-skip-fancybox',
        Once(root, { comment }) {
            root.each(node => {
                if (node.source?.input.file?.includes('@fancyapps')) {
                    node.before(comment({ text: 'rtl:ignore' }));
                }
            });
        },
    };

    return {
        name: 'build-rtl',
        configResolved(resolved) {
            config = resolved;
        },
        async writeBundle(options, bundle) {
            const { output } = await build({
                configFile: false,
                logLevel: 'warn',
                publicDir: false,
                base: config.base,
                resolve: { alias: config.resolve.alias },
                css: {
                    preprocessorOptions: config.css.preprocessorOptions,
                    postcss: { plugins: [skipFancybox, rtlcss()] },
                },
                build: {
                    write: false,
                    manifest: true,
                    cssTarget: config.build.cssTarget,
                    rollupOptions: { input: config.build.rollupOptions.input, output: config.build.rollupOptions.output },
                },
            });

            const cssOf = files => {
                const manifest = JSON.parse(files.find(file => file.fileName.endsWith('manifest.json')).source);

                return Object.entries(manifest).flatMap(([entry, chunk]) =>
                    [chunk.file, ...chunk.css ?? []]
                        .filter(file => file.endsWith('.css'))
                        .map((file, index) => [`${entry}#${index}`, file])
                );
            };

            const mirrored = new Map(cssOf(output));
            for (const [entry, file] of cssOf(Object.values(bundle))) {
                const { source } = output.find(item => item.fileName === mirrored.get(entry));
                fs.writeFileSync(path.join(options.dir, file.replace(/\.css$/, '.rtl.css')), source);
            }
        },
    };
}

export default defineConfig({
    plugins: [
        ...(process.env.BROTLI ? [compression({ algorithm: 'brotliCompress' })] : []),
        laravel({
            input: [
                'resources/themes/vendor.scss',
                'resources/themes/default/js/app.js',
                'resources/themes/mobile/js/app.js',
                'resources/themes/motor/js/app.js',
                'resources/themes/fresh/js/app.js',
                'resources/themes/nordic/js/app.js',
                'resources/themes/newspaper/js/app.js',
                'resources/css/bootstrap.scss',
                'resources/js/main.js',
            ],
            refresh: true,
        }),
        langPlugin(),
        rtlPlugin(),
    ],
    resolve: {
        alias: {
            js: path.resolve(import.meta.dirname, 'resources/js'),
            css: path.resolve(import.meta.dirname, 'resources/css'),
            themes: path.resolve(import.meta.dirname, 'resources/themes'),
            fa: path.resolve(import.meta.dirname, 'node_modules/@fortawesome/fontawesome-free'),
        },
    },
    css: {
        preprocessorOptions: {
            scss: {
                silenceDeprecations: ['import'],
                quietDeps: true,
            },
        },
    },
    build: {
        emptyOutDir: true,
        // Без него Vite пишет медиазапросы range-синтаксисом (width>=768px), который
        // не понимают Safari < 16.4 и старые Android: вёрстка разваливается. Не убирать
        cssTarget: ['chrome87', 'edge88', 'firefox78', 'safari13'],
        rollupOptions: {
            checks: {
                pluginTimings: false,
            },
            output: {
                assetFileNames: (assetInfo) => {
                    if (assetInfo.name?.match(/\.(woff|woff2|ttf)$/)) {
                        return 'fonts/[name][extname]';
                    }
                    return 'assets/[name]-[hash][extname]';
                },
            },
        },
    },
    esbuild: {
        legalComments: 'none'
    },
});
