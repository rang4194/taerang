<?php
class moonster_wehagoController extends moonster_wehago
{
    public function procMoonster_wehagoQuery()
    {
        $member = Context::get('logged_info');
        if (($member->is_admin ?? '') !== 'Y' || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
            || !in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
            return new BaseObject(-1, 'msg_not_permitted');
        }

        $action = Context::get('moon_operation');
        if (!in_array($action, ['title', 'service', 'home', 'launch', 'stop', 'snapshot'], true)) {
            return new BaseObject(-1, 'msg_invalid_request');
        }
        $mode = Context::get('moon_mode') ?? 'visible';
        if (!in_array($mode, ['visible', 'headless'], true)) {
            return new BaseObject(-1, 'msg_invalid_request');
        }
        $this->add('moon_wehago_result', $this->queryChrome($action, $mode));
    }

    private function queryChrome($action, $mode)
    {
        $node = 'C:/Program Files/nodejs/node.exe';
        if (!function_exists('proc_open') || !is_file($node)) {
            return '로컬 Node.js를 실행할 수 없습니다.';
        }
        $output = tmpfile();
        if (!$output) {
            return '조회 결과를 저장할 수 없습니다.';
        }
        $process = @proc_open(
            [$node, __DIR__ . '/query.cjs', $action, $mode],
            [['file', 'NUL', 'r'], $output, ['redirect', 1]],
            $pipes,
            __DIR__,
            null,
            ['bypass_shell' => true]
        );
        if (!is_resource($process)) {
            fclose($output);
            return 'Chrome 조회를 시작할 수 없습니다.';
        }
        $exit = proc_close($process);
        rewind($output);
        $raw = trim(stream_get_contents($output, $action === 'snapshot' ? 4 * 1024 * 1024 : 4096));
        fclose($output);
        $data = json_decode($raw, true);
        if ($exit === 0 && is_string($data['title'] ?? null)) {
            return $action === 'title' ? '조회 성공 · ' . $data['title'] : $data['title'];
        }
        return $raw ?: 'Chrome 조회에 실패했습니다.';
    }
}
