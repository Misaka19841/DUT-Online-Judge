#!/usr/bin/env bash
set -euo pipefail
umask 022

cd "$(dirname "$0")/judge_client/1/uoj_judger"
live=/home/local_main_judger/judge_client/uoj_judger
release=pypy3.12-v8.1.1-linux64
sha256=19c877d8afcdf15bd7a05cb757ed7a8ad78a2f974cbbef942c3fc7b1c8586b99

if [[ ! -x /opt/$release/bin/pypy3 ]]; then
    stage=$(mktemp -d /opt/.doj-pypy3.XXXXXXXX)
    trap 'rm -rf -- "$stage"' EXIT
    curl -fSL --retry 3 "https://downloads.python.org/pypy/$release.tar.gz" -o "$stage/pypy.tar.gz"
    printf '%s  %s\n' "$sha256" "$stage/pypy.tar.gz" | sha256sum --check
    tar -xzf "$stage/pypy.tar.gz" --no-same-owner -C "$stage"
    # Judged programs use -B, so build the standard library cache once.
    "$stage/$release/bin/pypy3" -I -S -m compileall -q -j 1 -x '/(test|tests|site-packages)/' \
        -s "$stage" -p /opt "$stage/$release/lib/pypy3.12"
    chmod -R go-w "$stage/$release"
    mv -T -- "$stage/$release" "/opt/$release"
fi

# Always build from the checkout updated by git pull.
programs=(main_judger run/compile run/run_program run/run_interaction builtin/judger/judger)
make -B -j2 "${programs[@]}"
if [[ -d $live && ! . -ef $live ]]; then
    for program in "${programs[@]}"; do
        tmp=$(mktemp "$live/$program.XXXXXXXX")
        install -m 755 "$program" "$tmp"
        mv -fT -- "$tmp" "$live/$program"
    done
fi
echo "PyPy 3 已上线"
