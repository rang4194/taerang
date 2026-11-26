<?php
class moonster_orcatestAdminController extends moonster_orcatest
{
    public function procMoonster_orcatestAdminTest()
    {
        $member = Context::get('logged_info');
        if (($member->is_admin ?? '') !== 'Y' || Context::getRequestMethod() !== 'POST') {
            return new BaseObject(-1, 'msg_not_permitted');
        }

        $pageId = Context::get('orca_page_id');
        $result = is_string($pageId) && preg_match('/\A[A-Za-z0-9][A-Za-z0-9_-]{0,127}\z/', $pageId)
            ? $this->testOrca($pageId)
            : '올바른 오르카 탭 ID를 입력하세요.';
        $_SESSION['moonster_orcatest_result'] = $result;
        $url = Context::get('orca_return_front') === '1'
            ? getNotEncodedUrl('', 'module', 'moonster_orcatest')
            : getNotEncodedUrl('', 'module', 'moonster_orcatest', 'act', 'dispMoonster_orcatestAdminContent');
        $this->setRedirectUrl($url);
    }

    private function testOrca($pageId)
    {
        if (!function_exists('proc_open')) {
            return 'PHP에서 proc_open을 사용할 수 없습니다.';
        }

        $output = tmpfile();
        if ($output === false) {
            return '결과를 담을 임시 파일을 만들 수 없습니다.';
        }
        $windows = PHP_OS_FAMILY === 'Windows';
        $cli = getenv('MOONSTER_ORCA_CLI');
        if (!$cli && $windows) {
            $localAppData = getenv('LOCALAPPDATA');
            $installedCli = $localAppData ? $localAppData . '/Programs/orca/resources/bin/orca.exe' : '';
            $cli = is_file($installedCli) ? $installedCli : 'orca.exe';
        }
        $cli = $cli ?: 'orca';
        $expression = 'location.pathname.endsWith("/modules/moonster_orcatest/probe.txt") && document.body.textContent.trim() === "Moonster Orca Test" ? "Moonster Orca Test" : null';
        $command = [$cli, 'eval', '--page', $pageId, '--expression', $expression, '--json'];
        $descriptors = [['file', $windows ? 'NUL' : '/dev/null', 'r'], $output, ['redirect', 1]];
        $process = @proc_open($command, $descriptors, $pipes, null, null, ['bypass_shell' => true]);
        if (!is_resource($process)) {
            fclose($output);
            return '오르카 CLI를 시작할 수 없습니다. PHP에서 실행 파일 경로를 확인하세요.';
        }

        $deadline = microtime(true) + 8;
        do {
            $status = proc_get_status($process);
            if (!$status['running']) {
                break;
            }
            usleep(50000);
        } while (microtime(true) < $deadline);

        if ($status['running']) {
            proc_terminate($process, 9);
        }
        proc_close($process);
        rewind($output);
        $raw = stream_get_contents($output, 16384);
        fclose($output);

        if ($status['running']) {
            return '오르카 응답 시간이 초과됐습니다.';
        }

        $data = json_decode($raw ?: '', true);
        if ($status['exitcode'] === 0 && is_array($data) && ($data['ok'] ?? $data['success'] ?? true) === true) {
            $result = $data['result'] ?? null;
            $title = is_array($result) ? ($result['result'] ?? null) : $result;
            return $title === 'Moonster Orca Test'
                ? '연결 성공 · Moonster Orca Test'
                : '오르카가 응답했습니다. 입력한 탭 ID가 테스트 페이지의 것인지 확인하세요.';
        }
        return '오르카 CLI 호출 실패 (종료 코드 ' . $status['exitcode'] . ").\n" . trim($raw ?: '');
    }
}
