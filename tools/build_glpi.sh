#!/bin/bash -eu

#
# ---------------------------------------------------------------------
#
# GLPI - Gestionnaire Libre de Parc Informatique
#
# http://glpi-project.org
#
# @copyright 2015-2026 Teclib' and contributors.
# @copyright 2003-2014 by the INDEPNET Development Team.
# @licence   https://www.gnu.org/licenses/gpl-3.0.html
#
# ---------------------------------------------------------------------
#
# LICENSE
#
# This file is part of GLPI.
#
# This program is free software: you can redistribute it and/or modify
# it under the terms of the GNU General Public License as published by
# the Free Software Foundation, either version 3 of the License, or
# (at your option) any later version.
#
# This program is distributed in the hope that it will be useful,
# but WITHOUT ANY WARRANTY; without even the implied warranty of
# MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
# GNU General Public License for more details.
#
# You should have received a copy of the GNU General Public License
# along with this program.  If not, see <https://www.gnu.org/licenses/>.
#
# ---------------------------------------------------------------------
#

SCRIPT_DIR=$(dirname $0)
WORKING_DIR=$(readlink -f "$SCRIPT_DIR/..")

if [ -e "$WORKING_DIR/.git" ]
then
    # Prevent script to corrupt user local Git repository
    echo "$WORKING_DIR/.git directory found!"
    echo "This script alters targetted directory and must not be run on a Git repository."
    exit 1
fi

# Tells the webpack configurations that assets are built for a release archive
# (i.e. source maps must not be generated).
export GLPI_BUILD_RELEASE=1

echo "Installing dependencies..."
# PHP dev dependencies are usefull at this point as they are used by some build operations
$WORKING_DIR/bin/console dependencies install --composer-options="--ignore-platform-reqs --prefer-dist --no-progress"

echo "Compiling locale files..."
$WORKING_DIR/bin/console tools:locales:compile

echo "Moving JS files into the /public directory..."
for file in $(find $WORKING_DIR/js -type f ! -path "$WORKING_DIR/js/src/*")
do
  mkdir --parents `echo $(dirname $file) | sed s#$WORKING_DIR/js#$WORKING_DIR/public/js#`
  mv $file `echo $file | sed s#$WORKING_DIR/js#$WORKING_DIR/public/js#`
done

echo "Removing source maps..."
# Source maps are only usefull to debug a Git installation.
find $WORKING_DIR/public -type f -name "*.map" -delete
# Remove the now dangling source map references, to prevent 404 errors in browsers dev tools.
find $WORKING_DIR/public -type f \( -name "*.js" -o -name "*.css" \) \
    -exec sed -i -E '\@^/[*/]# sourceMappingURL=@d' {} +

# Some files are loaded using their exact name, so they can never be served minified and are
# therefore not minified at all:
#  - webpack chunks, workers and assets, that are loaded by the webpack runtime (see `publicPath`
#    webpack option), and are named using either an ID or a hash;
#  - libraries that are imported as ES modules, as the import map is built on the unminified
#    paths (see `Glpi\Application\ImportMapGenerator::addModulesToImportMap()`).
no_minify_regex="^public/lib/[0-9a-f]+\.js$|^public/lib/[^/]+\.worker\.js$|^public/lib/(monaco|tablericons-definitions)\.js$"

echo "Minifying stylesheets..."
for file in $(cd $WORKING_DIR && find public -type f -iname "*.css" ! -iname "*.min.css" | grep -Ev "$no_minify_regex")
do
    echo "> $file"
    $WORKING_DIR/node_modules/.bin/csso $WORKING_DIR/$file \
        --output $WORKING_DIR/$(dirname $file)/$(basename $file ".css").min.css
done

echo "Minifying javascripts..."
for file in $(cd $WORKING_DIR && find public -type f -iname "*.js" ! -iname "*.min.js" | grep -Ev "$no_minify_regex")
do
    echo "> $file"
    $WORKING_DIR/node_modules/.bin/terser $WORKING_DIR/$file --mangle \
        --output $WORKING_DIR/$(dirname $file)/$(basename $file ".js").min.js
done

echo "Compiling SCSS..."
$WORKING_DIR/bin/console build:compile_scss

echo "Stripping locales sources..."
# Translations are read from the compiled `.mo` files, but the header of the `.po` files is still
# read at runtime to extract the `Language` and `Plural-Forms` metadata
# (see `front/locale.php` and `Glpi\Api\HL\Controller\CoreController::getTranslations()`).
# The `.po` files are therefore truncated to their header rather than being removed.
#
# Keep this step after the SCSS compilation command execution to prevent a `Application locales have to be compiled.` error.
for po_file in $WORKING_DIR/locales/*.po
do
    awk '{ if (in_header && /^[[:space:]]*$/) { exit }; print; if (/^msgid ""[[:space:]]*$/) { in_header = 1 } }' \
        "$po_file" > "$po_file.stripped"
    mv "$po_file.stripped" "$po_file"
done

echo "Removing dev files and directories..."
# Remove PHP dev dependencies that are not anymore used
composer update nothing --ansi --no-interaction --ignore-platform-reqs --no-dev --no-scripts --working-dir=$WORKING_DIR

# Remove hidden files and directories
find $WORKING_DIR -depth -iname ".*" -exec rm -rf {} \;

# Remove useless dev files and directories
dev_nodes=(
    "composer.json"
    "composer.lock"
    "composer-dependency-analyser.php"
    "docker-compose.yaml"
    "eslint.config.mjs"
    "js"
    "locales/glpi.pot"
    "Makefile"
    "node_modules"
    "package.json"
    "package-lock.json"
    "phpstan.neon"
    "phpstan.neon.dist"
    "phpunit.xml.dist"
    "playwright.config.ts"
    "playwright.isolated.config.ts"
    "PluginsMakefile.mk"
    "PluginsPhpCsFixer.php"
    "PluginsRector.php"
    "psalm.xml"
    "rector.php"
    "stubs"
    "tests"
    "tools"
    "tsconfig.json"
    "vendor/glpi-project/inventory_format/examples"
    "vendor/glpi-project/inventory_format/source_files"
    "vitest.config.ts"
)
for node in "${dev_nodes[@]}"
do
    rm -rf $WORKING_DIR/$node
done

echo "Removing unshipped PDF fonts..."
# PDF fonts are the largest part of the PHP dependencies, and some of them are redundant.
# Kept fonts are the core and PDF/A fonts, the regular DejaVu families (wide unicode coverage)
# and the CID-keyed CJK fonts.
pdf_fonts_dir="$WORKING_DIR/vendor/tecnickcom/tc-lib-pdf-font/target/fonts"
unshipped_fonts=(
    "dejavu/dejavu*condensed*"
    "dejavu/dejavusansextralight*"
    "freefont"
)
for font in "${unshipped_fonts[@]}"
do
    rm -rf $pdf_fonts_dir/$font
done

echo "Clearing Symfony cache compiled with dev dependencies..."
rm -rf $WORKING_DIR/files/_cache/*

echo "Generating file manifest..."
GLPI_ENVIRONMENT_TYPE=production $WORKING_DIR/bin/console build:generate_code_manifest -a crc32c

echo "Removing user generated files..."
# Remove user generated files (i.e. cache and log from CLI commands ran during release)
find $WORKING_DIR/files -depth -mindepth 2 -exec rm -rf {} \;
