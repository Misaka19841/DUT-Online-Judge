#!/usr/bin/env bash
set -euo pipefail
umask 022

if (( $# != 1 )); then
    echo "用法  bash judger/install-java21.sh /archives/java21-linux64.zip" >&2
    exit 2
fi
if (( EUID != 0 )) || [[ $(uname -m) != x86_64 ]]; then
    echo "请在 x86_64 判题容器内用 root 运行" >&2
    exit 2
fi
here=$(cd "$(dirname "$0")" && pwd -P)
src="$here/judge_client/1/uoj_judger"
live=/home/local_main_judger/judge_client/uoj_judger
release=doj-java21-21.0.13.1.2
sha256=ad955ba7da063c880cac851d5dd328da3343aab0f7298699c5ecb27e0a2f271e

# A URL from /image-bed names a local archive. Never fetch a user-supplied URL.
file=$1
case "$file" in
    /archives/*|public/archives/*|/public/archives/*|https://*/archives/*|http://*/archives/*)
        file=${file%%[?#]*}
        file="$here/../web/public/archives/${file##*/}" ;;
    /*) ;;
    *) file="$PWD/$file" ;;
esac
if [[ ! -f $file ]]; then
    echo "找不到上传的 Java 21 压缩包  $file" >&2
    exit 1
fi
stage=$(mktemp -d /opt/.doj-java21.XXXXXXXX)
trap 'rm -rf -- "$stage"' EXIT

# Only unpack the pinned payload, never arbitrary ZIP entries as root.
unzip -p "$file" "$release.tar.xz" | head -c 50M > "$stage/jdk.tar.xz"
printf '%s  %s\n' "$sha256" "$stage/jdk.tar.xz" | sha256sum --check
if [[ ! -e /opt/$release ]]; then
    if command -v xz >/dev/null; then
        tar -xJf "$stage/jdk.tar.xz" --no-same-owner -C "$stage"
    else
        python3 -I -m tarfile -e "$stage/jdk.tar.xz" "$stage"
    fi
    chmod -R go-w "$stage/$release"
    mv -T -- "$stage/$release" "/opt/$release"
fi
"/opt/$release/bin/javac" -version

# Build and test separately, even if the live judge is the checkout itself.
build="$stage/build"
mkdir -p "$build/run" "$build/builtin/judger"
cp -R "$src/Makefile" "$src/main_judger.cpp" "$src/include" "$build/"
cp "$src"/run/*.{cpp,h} "$build/run/"
cp "$src/builtin/judger/judger.cpp" "$build/builtin/judger/"
programs=(run/run_program run/compile run/run_interaction builtin/judger/judger main_judger)
make -C "$build" -j2 "${programs[@]}"
bash "$here/test-java21.sh" "$build"

publish() {
    local dir=$1 name tmp
    for name in "${programs[@]}"; do
        tmp=$(mktemp "$dir/$name.XXXXXXXX")
        install -m 755 "$build/$name" "$tmp"
        mv -fT -- "$tmp" "$dir/$name"
    done
}
publish "$src"
if [[ -d $live && ! $src -ef $live ]]; then
    publish "$live"
    bash "$here/test-java21.sh" "$live"
fi
echo "Java 21 安装完成"
