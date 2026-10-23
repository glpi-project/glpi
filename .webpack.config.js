
const webpack = require('webpack');
const { CleanWebpackPlugin } = require('clean-webpack-plugin');
const CopyWebpackPlugin = require('copy-webpack-plugin');
const MiniCssExtractPlugin = require('mini-css-extract-plugin');
const MonacoWebpackPlugin = require('monaco-editor-webpack-plugin');
const RtlCssPlugin = require('rtlcss-webpack-plugin');

const { globSync } = require('glob');
const path = require('path');

const libOutputPath = 'public/lib';
const scssOutputPath = 'css/lib';

// Mermaid diagram types shipped in the bundle, and the layout engines that none of them uses.
// The names are the ones of Mermaid's internal chunks (`<name>-<hash>.mjs`).
const mermaid_dist = path.resolve(__dirname, 'node_modules/mermaid/dist');
const mermaid_types = ['flowDiagram', 'sequenceDiagram', 'stateDiagram-v2'];
const mermaid_unused_layouts = ['cose-bilkent', 'elk', 'swimlanes'];
// Fail when a Mermaid upgrade renames one of these chunks: the replacement below would go wrong silently.
for (const name of [...mermaid_types, ...mermaid_unused_layouts]) {
    if (globSync(`${mermaid_dist}/chunks/mermaid.core/${name}-*.mjs`).length === 0) {
        throw new Error(`Mermaid chunk '${name}' not found: update the Mermaid lists in .webpack.config.js.`);
    }
}

/*
 * External libraries files build configuration.
 */
const config = {
    entry: function () {
        // Create an entry per file in lib/bundle directory.
        // Entry name will be name of the file (without ext).
        const entries = {};

        for (const ext of ['.js', '.scss']) {
            const files = globSync(path.resolve(__dirname, 'lib/bundles') + '/!(*.min)' + ext);
            for (const file of files) {
                const entry_name = path.basename(file, ext);
                if (entry_name in entries) {
                    throw new Error(`Duplicate bundle entry: '${entry_name}'.`);
                }
                entries[entry_name] = file;
            }
        }

        return entries;
    },
    output: {
        path: path.resolve(__dirname, libOutputPath),
        publicPath: '', // keep URLs relative to output path
    },
    module: {
        rules: [
            {
            // Load scripts with no compilation for packages that are directly providing "dist" files.
            // This prevents useless compilation pass and can also
            // prevents incompatibility issues with the webpack require feature.
            // It also removes existing sourcemaps that cannot be used correctly.
                test: /\.js$/,
                include: [
                    path.resolve(__dirname, 'node_modules/@fullcalendar'),
                    path.resolve(__dirname, 'node_modules/cystoscape'),
                    path.resolve(__dirname, 'node_modules/cytoscape-context-menus'),
                    path.resolve(__dirname, 'node_modules/jquery-migrate'),
                    path.resolve(__dirname, 'node_modules/rrule'),
                    path.resolve(__dirname, 'lib/blueimp/jquery-file-upload'),
                ],
                use: ['script-loader', 'strip-sourcemap-loader'],
            },
            {
                // Keep the lazy-loaded diagram types in mermaid.js, and not in a chunk shared with other bundles.
                include: mermaid_dist,
                parser: { dynamicImportMode: 'eager' },
            },
            {
                test: /\.json$/,
                type: 'json'
            },
            {
                // Test for a polyfill (or any file) and it won't be included in your
                // bundle
                test: path.resolve(__dirname, 'node_modules/jquery.fancytree/dist/modules/jquery.fancytree.ui-deps.js'),
                use: 'null-loader',
            },
            {
            // Build styles
                test: /\.css$/,
                use: [MiniCssExtractPlugin.loader, 'css-loader'],
            },
            {
            // Copy images and fonts
                test: /\.((gif|png|jp(e?)g)|(eot|ttf|svg|woff2?))$/,
                type: 'asset/resource',
                generator: {
                    filename: function (pathData) {
                        // Keep only relative path
                        let sanitizedPath = path.relative(__dirname, pathData.filename);

                        // Sanitize name
                        sanitizedPath = sanitizedPath.replace(/[^\\/\w-.]/, '');

                        // Remove the first directory (lib, node_modules, ...) and empty parts
                        // and replace directory separator by '/' (windows case)
                        sanitizedPath = sanitizedPath.split(path.sep)
                            .filter((part, index) => {
                                return '' != part && index != 0;
                            }).join('/');

                        return sanitizedPath;
                    },
                },
            },
            {
                // Build SCSS files
                test: /\.scss$/,
                use: [MiniCssExtractPlugin.loader, 'css-loader', 'sass-loader'],
            },
        ],
    },
    plugins: [
        new webpack.optimize.LimitChunkCountPlugin({
            maxChunks: 1,
        }),
        // Ship only the Mermaid diagram types a KB article needs: the others pull
        // several MB of layout engines into the single-chunk bundle.
        new webpack.NormalModuleReplacementPlugin(/(^|\/)(?!chunk-)[\w.-]+-[A-Z0-9]{8}\.mjs$/, (resource) => {
            const issuer = resource.contextInfo.issuer ?? '';
            if (!issuer.startsWith(mermaid_dist)) {
                return;
            }
            const name = path.basename(resource.request).replace(/-[A-Z0-9]{8}\.mjs$/, '');
            // The diagram types are loaded from the main file, the layout engines from internal chunks.
            const is_unused_type = path.basename(issuer) === 'mermaid.core.mjs' && !mermaid_types.includes(name);
            if (is_unused_type || mermaid_unused_layouts.includes(name)) {
                resource.request = path.resolve(__dirname, 'lib/mermaid/unsupported-diagram.js');
            }
        }),
        // KaTeX serves only for $$ math in Mermaid labels, and its CSS is not loaded.
        new webpack.NormalModuleReplacementPlugin(/^katex$/, (resource) => {
            if ((resource.contextInfo.issuer ?? '').startsWith(mermaid_dist)) {
                resource.request = path.resolve(__dirname, 'lib/mermaid/no-katex.js');
            }
        }),
        new webpack.ProvidePlugin(
            {
                process: 'process/browser.js', // required by some libs (including `popper.js`)
            }
        ),
        new CleanWebpackPlugin(
            {
                cleanOnceBeforeBuildPatterns: [
                    path.join(process.cwd(), libOutputPath + '/**/*'),
                    path.join(process.cwd(), scssOutputPath + '/**/*')
                ]
            }
        ), // Clean lib dir content
        new MiniCssExtractPlugin(), // Extract styles into CSS files
        new MonacoWebpackPlugin({
            'languages': ['html', 'javascript', 'typescript', 'json', 'markdown', 'twig', 'css', 'scss', 'shell'],
            // No hardcoded publicPath: see runtime override in lib/bundles/monaco.js
        }),
        new RtlCssPlugin('[name].rtl.css'), // Generate RTL CSS files
    ],
    resolve: {
        fallback: {
            "path": require.resolve("path-browserify"),
        },
        // Use only main file in requirement resolution as we do not yet handle modules correctly
        mainFields: [
            'main',
        ],
        // Aliases for @tiptap/pm submodules - v3 has files at dist/{module}/index.cjs
        alias: {
            '@tiptap/pm/commands': path.resolve(__dirname, 'node_modules/@tiptap/pm/dist/commands/index.cjs'),
            '@tiptap/pm/dropcursor': path.resolve(__dirname, 'node_modules/@tiptap/pm/dist/dropcursor/index.cjs'),
            '@tiptap/pm/gapcursor': path.resolve(__dirname, 'node_modules/@tiptap/pm/dist/gapcursor/index.cjs'),
            '@tiptap/pm/history': path.resolve(__dirname, 'node_modules/@tiptap/pm/dist/history/index.cjs'),
            '@tiptap/pm/keymap': path.resolve(__dirname, 'node_modules/@tiptap/pm/dist/keymap/index.cjs'),
            '@tiptap/pm/model': path.resolve(__dirname, 'node_modules/@tiptap/pm/dist/model/index.cjs'),
            '@tiptap/pm/schema-list': path.resolve(__dirname, 'node_modules/@tiptap/pm/dist/schema-list/index.cjs'),
            '@tiptap/pm/state': path.resolve(__dirname, 'node_modules/@tiptap/pm/dist/state/index.cjs'),
            '@tiptap/pm/tables': path.resolve(__dirname, 'node_modules/@tiptap/pm/dist/tables/index.cjs'),
            '@tiptap/pm/transform': path.resolve(__dirname, 'node_modules/@tiptap/pm/dist/transform/index.cjs'),
            '@tiptap/pm/view': path.resolve(__dirname, 'node_modules/@tiptap/pm/dist/view/index.cjs'),
        },
    },
    mode: 'none', // Force 'none' mode, as optimizations will be done on release process
    // Source maps are only usefull to debug a Git installation, they are not shipped in release archives
    devtool: process.env.GLPI_BUILD_RELEASE === '1' ? false : 'source-map',
    cache: {
        type: 'filesystem', // Persist build cache in `node_modules/.cache/webpack`
        buildDependencies: {
            // Invalidate cache when this config or npm patches change (patched packages keep their version)
            config: [__filename, path.resolve(__dirname, 'tools/patches/npm') + '/'],
        },
        maxAge: 1000 * 60 * 60 * 24 * 7, // Drop cache entries unused for 7 days, to limit the cache size
        compression: 'brotli',
    },
    stats: {
        // Limit verbosity to only usefull information
        all: false,
        errors: true,
        errorDetails: true,
        warnings: true,

        entrypoints: true,
        timings: true,
    },
};

// Copy raw JS, SCSS files and SVG files
const filesToCopy = [
    // JS files
    {
        package: '@fullcalendar/core',
        from: 'locales/*.js',
    },
    {
        package: 'flatpickr',
        context: 'dist',
        from: 'l10n/*.js',
    },
    {
        package: 'flatpickr',
        context: 'dist',
        from: 'themes/*.css',
    },
    {
        package: 'select2',
        context: 'dist',
        from: 'js/i18n/*.js',
    },
    {
        package: 'tinymce',
        from: 'skins/**/*',
    },
    {
        package: 'tinymce-i18n',
        from: 'langs8/*.js',
    },
    // SCSS files
    {
        package: 'rfs',
        from: 'scss.scss',
        to: scssOutputPath,
    },
    {
        package: 'select2',
        from: 'dist/css/select2.css',
        to: scssOutputPath,
    },
    {
        package: 'tinymce',
        from: 'skins/ui/oxide*/skin.css',
        to: scssOutputPath,
    },
    {
        package: 'swagger-ui-dist',
        from: 'oauth2-redirect.js'
    },
    // SVG files
    {
        package: '@glpi-project/illustrations',
        context: 'dist',
        from: '*.svg',
    },
    // JSON files
    {
        package: '@glpi-project/illustrations',
        context: 'dist',
        from: '*.json',
    },
];

const copyPatterns = [];

// See https://github.com/glpi-project/glpi/issues/17745
copyPatterns.push({
    from:    path.resolve(__dirname, 'node_modules/flatpickr/dist/l10n/cat.js'),
    to:      path.resolve(__dirname, libOutputPath + '/flatpickr/l10n/ca.js'),
    toType:  'file',
});

for (let s = 0; s < filesToCopy.length; s++) {
    const specs = filesToCopy[s];
    const to = (specs.to || libOutputPath) + '/' + specs.package.replace(/^@/, ''); // remove leading @ in case of prefixed package

    let context = 'node_modules/' + specs.package;
    if (Object.prototype.hasOwnProperty.call(specs, 'context')) {
        context += '/' + specs.context;
    }

    const copyParams = {
        context: path.resolve(__dirname, context),
        from:    specs.from,
        to:      path.resolve(__dirname, to),
        toType:  'dir',
    };

    if (Object.prototype.hasOwnProperty.call(specs, 'ignore')) {
        copyParams.ignore = specs.ignore;
    }

    copyPatterns.push(copyParams);
}

config.plugins.push(new CopyWebpackPlugin({patterns:copyPatterns}));

module.exports = config;
