#!/usr/bin/env bash
set -euo pipefail

# semantic-release supplies the tag before creating it in Git.
script_dir=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
cd -- "$script_dir/.."

if [[ -z ${LIBSH_DIR:-} || ! -r $LIBSH_DIR/lib.sh ]]; then
	printf 'Set LIBSH_DIR to the installed libsh library directory (see docs/CONTRIBUTING.md).\n' >&2
	exit 1
fi
# shellcheck source=/dev/null
. "$LIBSH_DIR/lib.sh"
if ! declare -F lib::opt::parse >/dev/null || ! declare -F lib::log::print_success >/dev/null; then
	printf 'Release builds require libsh 0.7.0 or newer.\n' >&2
	exit 1
fi

# shellcheck disable=SC2034 # Consumed by the libsh option parser.
OPTS=("-v,--version:version:1:optional" ",--check-prerequisites:check_prerequisites:0:optional" "-h,--help:help:0:optional")
# shellcheck disable=SC2034
declare -A OPTS_HELP=(
	[version]="Git tag to embed in the release phar"
	[check_prerequisites]="Check for release build tools and exit"
	[help]="Show usage"
)
declare -A OPTS_VALUES=()
lib::opt::parse "$@"
[[ ${OPTS_VALUES[help]:-} != 1 ]] || exit 0

for tool in php composer jq box tar zip sha256sum sort find xargs; do
	if ! lib::os::is_executable "$tool"; then
		lib::log::print_error "Missing release prerequisite: $tool"
		exit 1
	fi
done
if [[ ${OPTS_VALUES[check_prerequisites]:-} == 1 ]]; then
	lib::log::print_success "Release prerequisites are installed."
	exit 0
fi
tag=${OPTS_VALUES[version]:?supply --version with the release tag}
if [[ ! $tag =~ ^v0\.[1-9][0-9]*\.(0|[1-9][0-9]*)$ ]]; then
	lib::log::print_error "Expected a 0.x release tag starting at v0.1.0, got: $tag"
	exit 1
fi
lib::log::print_info "Building plead $tag"
composer install --no-dev --no-interaction --prefer-dist

# semantic-release prepares assets before it creates the tag.
config=$(mktemp ./box.release.XXXXXX.json)
trap 'rm -f "$config"' EXIT
jq --arg version "$tag" 'del(.["git-version"]) | .replacements["git-version"] = $version' box.json >"$config"
box compile --config="$config"
php dist/plead.phar --version | grep -Fx "plead $tag"

files=(bin src config/schema.sql resources vendor composer.json composer.lock LICENSE)
tar -czf dist/plead.tar.gz "${files[@]}"
zip -qr dist/plead.zip "${files[@]}"
composer build:checksums
(cd dist && sha256sum --check CHECKSUMS_SHA256.txt)
lib::log::print_success "Release artifacts are ready in dist/."
