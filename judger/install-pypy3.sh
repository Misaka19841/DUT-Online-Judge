#!/usr/bin/env bash
set -euo pipefail
umask 022

if (( $# > 1 )); then
    echo "用法: bash judger/install-pypy3.sh [/archives/pypy3-linux64.zip]" >&2
    exit 2
fi
judger_dir=$(cd "$(dirname "$0")" && pwd -P)
live=/home/local_main_judger/judge_client/uoj_judger
release=pypy3.12-v8.1.1-linux64
sha256=19c877d8afcdf15bd7a05cb757ed7a8ad78a2f974cbbef942c3fc7b1c8586b99

verify_pypy() {
    printf '%s  %s\n' "$sha256" "$stage/pypy.tar.gz" | sha256sum --check
}

load_uploaded_zip() {
    local file=$1
    case "$file" in
        /archives/*|public/archives/*|/public/archives/*|https://*/archives/*|http://*/archives/*)
            file=${file%%[?#]*}
            file="$judger_dir/../web/public/archives/${file##*/}" ;;
        /*) ;;
        *) file="$PWD/$file" ;;
    esac
    if [[ ! -f "$file" ]]; then
        echo "找不到上传的 PyPy 3 压缩包：$file" >&2
        return 1
    fi
    echo "从本地安装 PyPy 3 · $file"
    # Read only the pinned payload from the public upload, never extract the ZIP as root.
    unzip -p "$file" "$release.tar.gz" | head -c 50M > "$stage/pypy.tar.gz"
    verify_pypy
}

fetch_pypy() {
    local route=$1
    shift
    local -a proxy=()
    case "$route" in
        direct) proxy=(--proxy '' --noproxy '*') ;;
        env)    ;; # Honor the existing curl proxy environment.
        *)      proxy=(--proxy "$route" --noproxy '') ;;
    esac
    curl -q -fSL --proto '=https' --connect-timeout 5 "${proxy[@]}" "$@" \
        "https://downloads.python.org/pypy/$release.tar.gz"
}

download_pypy() {
    local dst gw host route elapsed priority
    local -a hosts=(127.0.0.1 '[::1]' host.docker.internal) routes=(direct)
    # Linux Docker bridges expose the host as the default gateway. On x86-64
    # /proc/net/route stores IPv4 addresses in little-endian hex.
    if [[ -r /proc/net/route ]]; then
        while read -r _ dst gw _; do
            [[ $dst == 00000000 && $gw != 00000000 && $gw =~ ^[[:xdigit:]]{8}$ ]] || continue
            printf -v host '%d.%d.%d.%d' "0x${gw:6:2}" "0x${gw:4:2}" "0x${gw:2:2}" "0x${gw:0:2}"
            hosts+=("$host")
        done < /proc/net/route
    fi
    for host in "${hosts[@]}"; do
        routes+=("http://$host:7890" "socks5h://$host:7890")
    done
    if [[ -n ${https_proxy:-}${HTTPS_PROXY:-}${all_proxy:-}${ALL_PROXY:-} ]]; then
        routes+=(env)
    fi

    # Prefer working 7890 proxies. Keep failed probes last in case ranges are blocked.
    for route in "${routes[@]}"; do
        (
            case "$route" in
                direct) priority=2 ;;
                env)    priority=1 ;;
                *)      priority=0 ;;
            esac
            elapsed=$(fetch_pypy "$route" -s --range 0-1023 --max-filesize 65536 \
                --max-time 6 -o /dev/null -w '%{time_total}' 2>/dev/null) || priority=$((priority + 3))
            printf '%s %s %s\n' "$priority" "${elapsed:-0}" "$route" >> "$stage/routes"
        ) &
    done
    wait

    while read -r priority elapsed route; do
        echo "下载 PyPy 3 · $route"
        if fetch_pypy "$route" --max-time 600 --speed-limit 1024 --speed-time 20 \
                -o "$stage/pypy.tar.gz" && verify_pypy; then
            return 0
        fi
    done < <(LC_ALL=C sort -k1,1n -k2,2n "$stage/routes")
    echo "PyPy 3 下载失败，所有线路均未取得校验通过的安装包。" >&2
    return 1
}

if [[ ! -x /opt/$release/bin/pypy3 ]]; then
    stage=$(mktemp -d /opt/.doj-pypy3.XXXXXXXX)
    trap 'rm -rf -- "$stage"' EXIT
    if (( $# == 1 )); then
        load_uploaded_zip "$1"
    else
        download_pypy
    fi
    tar -xzf "$stage/pypy.tar.gz" --no-same-owner -C "$stage"
    # Judged programs use -B, so build the standard library cache once.
    "$stage/$release/bin/pypy3" -I -S -m compileall -q -j 1 -x '/(test|tests|site-packages)/' \
        -s "$stage" -p /opt "$stage/$release/lib/pypy3.12"
    chmod -R go-w "$stage/$release"
    mv -T -- "$stage/$release" "/opt/$release"
fi

# Always build from the checkout updated by git pull.
cd "$judger_dir/judge_client/1/uoj_judger"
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
