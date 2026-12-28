#!/bin/sh
# The package for the plugin directory of WordPress, in build/versionbell-reporter.
#
#   sh tests/wordpress-org.sh
#
# It is the plugin without its "Update URI" header, which the directory does not accept: there it is for a copy from
# somewhere else, and tells WordPress not to look for updates under the same name in the directory.
set -eu
cd "$(dirname "$0")/.."
rm -rf build
mkdir -p build
cp -R versionbell-reporter build/versionbell-reporter
grep -v '^ \* Update URI: ' versionbell-reporter/versionbell-reporter.php > build/versionbell-reporter/versionbell-reporter.php
