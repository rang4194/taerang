<?php

namespace Rhymix\Modules\Moonster_Payroll\Models;

/**
 * 팀스(택스앤톡) 급여대장 상세 조회 T-7
 *  - 토큰·서버·규칙은 급여 자료 DB 파일(setting 표)에 저장 (코드·GitHub·라이믹스 DB에는 없음)
 *  - 가져와도 바로 바꾸지 않음: 결과 창에서 체크한 것만 반영
 *  - 규칙: 이미 있는 자료와 다를 때 시트 수집 칸 상태별로 check(미리 체크) / ask(체크 안 함, 확인 필요) / skip(가져오지 않음)
 */
class Teams
{
	public const SERVERS = ['prod' => 'https://taxntalk.com/api/v1', 'dev' => ''];
	public const RULES = ['작업 필요' => 'check', '재작업' => 'check', '신고 대기' => 'ask', '완료' => 'ask', '대상 아님' => 'skip', '참고' => 'skip'];
	public const RULE_LABELS = ['check' => '미리 체크해 둠', 'ask' => '체크 안 함 (확인 필요)', 'skip' => '가져오지 않음'];

	public static function token(): string
	{
		return Store::getSetting('teams_token');
	}

	public static function rules(): array
	{
		$saved = json_decode(Store::getSetting('teams_rules'), true) ?: [];
		$out = [];
		foreach (self::RULES as $st => $def)
		{
			$out[$st] = isset($saved[$st]) && isset(self::RULE_LABELS[$saved[$st]]) ? $saved[$st] : $def;
		}
		return $out;
	}

	public static function settings(): array
	{
		$ready = Store::ready();
		$tok = $ready ? self::token() : '';
		return [
			'ready' => $ready,
			'server' => $ready ? (Store::getSetting('teams_server', 'prod') === 'dev' ? 'dev' : 'prod') : 'prod',
			'dev_url' => $ready ? Store::getSetting('teams_dev_url') : '',
			'token_saved' => $tok !== '',
			'token_tail' => $tok !== '' ? substr($tok, -4) : '',
			'rules' => $ready ? self::rules() : self::RULES,
			'rule_labels' => self::RULE_LABELS,
			'last_check' => $ready ? (json_decode(Store::getSetting('teams_last_check'), true) ?: null) : null,
		];
	}

	/**
	 * @throws \Exception
	 */
	public static function saveSettings(array $in): void
	{
		if (!Store::ready())
		{
			throw new \Exception('먼저 설정 › 저장소에서 DB 파일을 연결해 주세요');
		}
		$tok = trim((string)($in['teams_token'] ?? ''));
		if (($in['teams_token_remove'] ?? '') === 'Y')
		{
			Store::setSetting('teams_token', '');
		}
		elseif ($tok !== '')
		{
			if (!preg_match('/^[A-Za-z0-9._~+\/=-]{16,2048}$/', $tok))
			{
				throw new \Exception('토큰 모양이 이상해요. 담당자에게 받은 글자를 앞뒤 빈칸 없이 그대로 붙여 넣어 주세요');
			}
			Store::setSetting('teams_token', $tok);
		}
		Store::setSetting('teams_server', ($in['teams_server'] ?? '') === 'dev' ? 'dev' : 'prod');
		$dev = trim((string)($in['teams_dev_url'] ?? ''));
		if ($dev !== '' && !preg_match('#^https://[a-z0-9.-]+(/[A-Za-z0-9._/-]*)?$#i', $dev))
		{
			throw new \Exception('개발 서버 주소는 https:// 로 시작해야 해요');
		}
		Store::setSetting('teams_dev_url', rtrim($dev, '/'));
		$rules = [];
		$i = 0;
		foreach (self::RULES as $st => $def)
		{
			$v = (string)($in['rule_' . $i++] ?? $def);
			$rules[$st] = isset(self::RULE_LABELS[$v]) ? $v : $def;
		}
		Store::setSetting('teams_rules', json_encode($rules, JSON_UNESCAPED_UNICODE));
	}
}
