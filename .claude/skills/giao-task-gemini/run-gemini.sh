#!/usr/bin/env bash
# CHỨC NĂNG FILE: Giao một đề bài cho Gemini (agy) chạy trong git worktree riêng.
# INPUT : <model> <worktree> <de-bai.md> [conversation_id]; GEMINI_TIMEOUT (giây, mặc định 1500).
# OUTPUT: câu trả lời của Gemini, conversation_id và danh sách file đã đổi.
# SIDE EFFECT: Gemini sửa file trong worktree; dùng hồ sơ agy riêng ở ~/.agy-worker.
set -uo pipefail

[ $# -ge 3 ] || { echo "Cách dùng: run-gemini.sh <model> <worktree> <de-bai.md> [conversation_id]" >&2; exit 2; }
model=$1; worktree=$2; brief=$3; conversation=${4:-}

[ -s "$brief" ] || { echo "Không thấy đề bài: $brief" >&2; exit 2; }
# Quy tắc chung: agent phụ bị hủy khi lượt kết thúc, làm Gemini dừng mà chưa sửa gì.
rules='Quy tắc chạy: KHÔNG tạo subagent, tự làm hết trong lượt này. Chỉ đọc các file đề bài nêu và file bạn sửa; không dò thêm hệ thống, không đoán tên file, không đọc lại file đã đọc nếu nó chưa đổi. Nếu đề bài lệch với code hoặc thiếu thông tin bắt buộc thì được đọc thêm đúng file cần thiết và ghi lại trong báo cáo.'
prompt="$rules

$(cat "$brief")"
cd "$worktree" || exit 2

# Chỉ chạy trong worktree phụ, không bao giờ trong thư mục làm việc chính.
git_dir=$(git rev-parse --absolute-git-dir 2>/dev/null) || { echo "Không phải git worktree: $worktree" >&2; exit 2; }
case "$git_dir" in
  */worktrees/*) ;;
  *) echo "Từ chối: $worktree là thư mục chính, không phải worktree phụ." >&2; exit 2 ;;
esac

# Hồ sơ riêng: không có MCP và không có quyền lệnh cấp sẵn.
profile="$HOME/.agy-worker"
mkdir -p "$profile"
profile_win=$(cygpath -w "$profile")
out=$(mktemp)
trap 'rm -f "$out"' EXIT

# Dấu vân tay nội dung worktree, để biết Gemini có thật sự sửa gì không.
fingerprint() { { git diff HEAD; git ls-files -o --exclude-standard -z | xargs -0 -r sha1sum; } | sha1sum; }
before=$(fingerprint)

# Chạy một lượt: in câu trả lời, lưu conversation_id vào biến conversation, mã thoát vào code.
run_once() {
  local args=(--model "$model" --mode accept-edits --output-format json)
  [ -n "$conversation" ] && args+=(--conversation "$conversation")
  USERPROFILE="$profile_win" HOME="$profile_win" \
    timeout -k 5 "${GEMINI_TIMEOUT:-1500}" agy "${args[@]}" -p "$1" </dev/null >"$out"
  code=$?
  node -e '
    const raw = require("fs").readFileSync(0, "utf8")
    try {
      const r = JSON.parse(raw)
      console.log(r.response || "(không có câu trả lời)")
      console.log("\nstatus:", r.status, "| conversation_id:", r.conversation_id, "| tokens:", r.usage?.total_tokens)
    } catch { console.log(raw || "(không có đầu ra)") }
  ' <"$out"
  conversation=$(node -e 'try { console.log(JSON.parse(require("fs").readFileSync(0, "utf8")).conversation_id || "") } catch {}' <"$out")
  echo "exit: $code"
}

run_once "$prompt"

# Neon hay dừng sau khi mới đọc code mà vẫn báo SUCCESS: nhắc làm tiếp đúng một lần.
if [ "$code" -eq 0 ] && [ -n "$conversation" ] && [ "$before" = "$(fingerprint)" ]; then
  echo "--- Chưa có file nào đổi, nhắc Gemini làm tiếp"
  run_once "Lượt trước bạn mới đọc code và chưa sửa file nào. Hãy thực hiện TOÀN BỘ đề bài ngay bây giờ bằng công cụ sửa file, không chạy lệnh terminal. Chỉ kết thúc khi mọi mục trong \"Yêu cầu\" và \"Test\" đã nằm trong file, rồi báo cáo."
fi
[ "$before" = "$(fingerprint)" ] && echo "CẢNH BÁO: Gemini không sửa file nào, dù status có thể là SUCCESS."
echo "--- File đã đổi"
git status --short
exit $code
