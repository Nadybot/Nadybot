#!/usr/bin/env bash

# Find a PHP binary that can run the bot and its dev tools.
# Nadybot requires PHP >= 8.3, so we prefer the php83 binary and fall
# back to whatever `php` points to, accepting only PHP >= 8.3.
findPhpBinary() {
  local candidate
  for candidate in php83 php; do
    if command -v "${candidate}" &>/dev/null; then
      if "${candidate}" -r 'exit(version_compare(PHP_VERSION, "8.3", ">=") ? 0 : 1);' &>/dev/null; then
        echo "${candidate}"
        return 0
      fi
    fi
  done
  return 1
}

psalmCheck() {
  if [ -e "${BINDIR}/psalm.phar" ]; then
    OUTPUT=$("${PHP_BIN}" "${BINDIR}/psalm.phar" --show-info=true --no-progress --output-format=pylint 2>&1)
  else
    OUTPUT=$("${PHP_BIN}" "${VENDOR}/vimeo/psalm/psalm" --show-info=true --no-progress --output-format=pylint 2>&1)
  fi
  if [ $? -ne 0 ]; then
    echo "$OUTPUT"
    exit 1
  fi
}

phpCsFixer() {
  if [ -z "$CHANGED_FILES" ]; then
    exit 0
  fi

  if [ ! -e "${BINDIR}/php-cs-fixer.phar" ]; then
    exit 0
  fi
  if ! grep -qE "^(\\.php-cs-fixer(\\.dist)?\\.php|composer\\.lock)$" <<< "${CHANGED_FILES}"; then
    EXTRA_ARGS=$(printf -- '--path-mode=intersection\n--\n%s' "${CHANGED_FILES}" | grep -P '^src')
  else
    EXTRA_ARGS=''
  fi
  OUTPUT=$("${PHP_BIN}" -dopcache.enable_cli=1 "${BINDIR}/php-cs-fixer.phar" fix --config=.php-cs-fixer.dist.php -v --dry-run --stop-on-violation --using-cache=no ${EXTRA_ARGS} 2>&1)
  if [ $? -ne 0 ]; then
    echo "$OUTPUT"
    exit 1
  fi
}

phpStanCheck() {
  OUTPUT=$("${PHP_BIN}" -dopcache.enable_cli=1 -d memory_limit=2G "${VENDOR}/phpstan/phpstan/phpstan.phar" --no-progress -n --no-ansi analyse --error-format raw 2>&1)
  if [ $? -ne 0 ]; then
    echo "$OUTPUT"
    exit 1
  fi
}

phpCsCheck() {
  if [ -n "$CHANGED_FILES" ]; then
    EXTRA_ARGS=$(grep -P '^src' <<< "${CHANGED_FILES}")
    if [ -n "${EXTRA_ARGS}" ]; then
      "${PHP_BIN}" -dopcache.enable_cli=1 "${BINDIR}/phpcs" --cache --ignore=vendor --ignore=Stubs ${EXTRA_ARGS} -q --report=emacs
    else
      exit 0
    fi
  fi
}

magoCheck() {
  OUTPUT=$("${PHP_BIN}" "${BINDIR}/mago" lint --reporting-format=short 2>&1 && "${PHP_BIN}" "${BINDIR}/mago" analyze --reporting-format=short --minimum-fail-level=note 2>&1)
  if [ $? -ne 0 ]; then
    echo "$OUTPUT"
    exit 1
  fi
}

# The recipe files and item_sources.json have to keep the layout of
# .agents/skills/recipe-json/format.php, which also lays them out again.
recipeLayoutCheck() {
  OUTPUT=$("${PHP_BIN}" .agents/skills/recipe-json/format.php --check 2>&1)
  if [ $? -ne 0 ]; then
    echo "These recipe files are not laid out, lay them out with 'php .agents/skills/recipe-json/format.php':"
    echo "$OUTPUT"
    exit 1
  fi
}

valeCheck() {
  if command -v vale &> /dev/null; then
    if [ -n "${CHANGED_FILES}" ]; then
      CHANGED_FILES=$(grep -P '^src/' <<<"${CHANGED_FILES}" | grep -P -v 'src/websetup')
    else
      CHANGED_FILES="src/Api src/Core src/Modules src/Patcher src/Scripts"
    fi
    OUTPUT=$(vale ${CHANGED_FILES} 2>&1)
    if [ $? -ne 0 ]; then
      echo "$OUTPUT"
      exit 1
    fi
  fi
}

spectralCheck() {
  if command -v spectral &> /dev/null; then
    OUTPUT=$(spectral lint -F hint src/Core/Modules/SETUP/html/api.json html/api.json)
    if [ $? -ne 0 ]; then
      echo "$OUTPUT"
      exit 1
    fi
  fi
}

codespellCheck() {
  if command -v codespell &> /dev/null; then
    if [ -n "$CHANGED_FILES" ]; then
      codespell ${CHANGED_FILES}
    fi
  fi
}

phpUnitCheck() {
  OUTPUT=$(XDEBUG_MODE=coverage "${PHP_BIN}" "${BINDIR}/phpunit" 2>&1)
  if [ $? -ne 0 ]; then
    echo "$OUTPUT"
    exit 1
  fi
}

export XDEBUG_MODE=off

export CHANGED_FILES=$(git diff --cached --name-only --diff-filter=ACMRTUXB | grep -v var_dump.yml | grep -v tests.sh)

if [ -n "$CHANGED_FILES" ] && grep -i -r -n -m 1 -s var_dump ${CHANGED_FILES}; then
  exit 1
fi

if [ -n "$CHANGED_FILES" ] && grep -i -r -n -m 1 -s -P "\\\\{[^,]+\\};" ${CHANGED_FILES}; then
  exit 1
fi

PHP_BIN=$(findPhpBinary)
if [ -z "${PHP_BIN}" ]; then
  echo "Could not find a PHP binary of at least version 8.3 (tried: php83, php)" >&2
  exit 1
fi

COMPOSER_BIN=$(command -v composer)
if [ -z "${COMPOSER_BIN}" ]; then
  echo "Composer not found in your PATH" >&2
  exit 1
fi

export VENDOR=$("${PHP_BIN}" "${COMPOSER_BIN}" config vendor-dir)
export BINDIR=$("${PHP_BIN}" "${COMPOSER_BIN}" config bin-dir)
if [ ! -d "${VENDOR}" ] || [ ! -d "${BINDIR}" ]; then
  echo "Could not determine the vendor and bin directories" >&2
  exit 1
fi


declare -a tasks
declare -a results

tasks+=( phpUnitCheck )
tasks+=( psalmCheck )
tasks+=( phpStanCheck )
tasks+=( phpCsCheck )
tasks+=( codespellCheck )
tasks+=( phpCsFixer )
tasks+=( magoCheck )
tasks+=( recipeLayoutCheck )
tasks+=( spectralCheck )
tasks+=( valeCheck )

for task in ${tasks[@]}; do
  $task &
done

for task in ${tasks[@]}; do
  wait -n
  results+=( $? )
done

for result in ${results[@]}; do
  if [ $result -ne 0 ]; then
    exit 1
  fi
done
exit 0
