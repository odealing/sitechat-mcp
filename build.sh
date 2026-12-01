#!/usr/bin/env bash
# Builds the installable files into dist/:
#   sitechat-mcp.zip            → WordPress: Plugins → Add New → Upload Plugin
#   sitechat-wordpress.plugin   → Claude: install the plugin file
set -e
cd "$(dirname "$0")"
rm -rf dist && mkdir -p dist/tmp
cp -r wordpress-plugin dist/tmp/sitechat-mcp
(cd dist/tmp && zip -qr ../sitechat-mcp.zip sitechat-mcp -x '*.DS_Store')
(cd claude-plugin && zip -qr ../dist/sitechat-wordpress.plugin . -x '*.DS_Store')
rm -rf dist/tmp
ls -la dist
