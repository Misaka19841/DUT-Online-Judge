#!/usr/bin/env bash
# Run the same compiler and JVM sandbox used for a CPU submission.
set -euo pipefail
run=$(cd "${1:-/home/local_main_judger/judge_client/uoj_judger}/run" && pwd -P)
tmp=$(mktemp -d /tmp/doj-java21.XXXXXXXX)
trap 'rm -rf -- "$tmp"' EXIT
mkdir "$tmp/work"
cd "$tmp/work"
cat > answer.code <<'JAVA'
import java.util.*;
public class Main {
    public static void main(String[] args) {
        Scanner in = new Scanner(System.in);
        var pair = List.of(in.nextInt(), in.nextInt());
        System.out.println(Runtime.version().feature() + " " + (pair.getFirst() + pair.getLast()));
    }
}
JAVA
echo '19 23' > "$tmp/input"

check_stage() {
    local stage=$1 verdict= code= status=0
    shift
    "$run/run_program" --show-trace-details --res="$tmp/$stage.res" --err="$tmp/$stage.err" \
        "$@" 2>"$tmp/$stage.trace" || status=$?
    if [[ -s $tmp/$stage.res ]]; then
        read -r verdict _ _ code < "$tmp/$stage.res"
    fi
    # run_program may return zero even if the sandbox rejects the child.
    if [[ $status != 0 || $verdict != 0 || $code != 0 ]]; then
        echo "Java 21 自检失败 · $stage" >&2
        head -n 10 "$tmp/$stage.res" "$tmp/$stage.err" >&2 || true
        grep '^check file permission ' "$tmp/$stage.trace" | tail -n 3 >&2 || true
        tail -n 6 "$tmp/$stage.trace" >&2
        return 1
    fi
}

check_stage compile --type=compiler --tl=15 --ml=512 --ol=64 --in=/dev/null --out=stderr \
    "$run/compile" --custom "$run/runtime" --lang Java21 answer
check_stage run --type=java21 --tl=1 --ml=256 --ol=64 --in="$tmp/input" --out="$tmp/output" answer
if [[ $(<"$tmp/output") != '21 42' ]]; then
    echo "Java 21 版本或输出异常，预期 21 42，收到 $(<"$tmp/output")" >&2
    exit 1
fi
echo "Java 21 沙箱编译、运行和答案校验通过"
