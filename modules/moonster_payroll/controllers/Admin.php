<?php

namespace Rhymix\Modules\Moonster_Payroll\Controllers;

use Context;
use Rhymix\Modules\Moonster_Payroll\Models\Config;
use Rhymix\Modules\Moonster_Payroll\Models\Job;
use Rhymix\Modules\Moonster_Payroll\Models\Sheet;
use Rhymix\Modules\Moonster_Payroll\Models\Xlsx;

/**
 * 관리자: 구글 시트 설정·연결 확인 + 페이지 목록 + 서버 점검 + 남은 작업 파일 지우기
 */
class Admin extends Base
{
	public function dispMoonster_payrollAdminIndex()
	{
		Job::protectRoot();
		Job::cleanup();

		$args = new \stdClass;
		$args->module = 'moonster_payroll';
		$output = executeQueryArray('moonster_payroll.getInstances', $args);
		$config = Config::get();

		// 연결 확인: 이번 달 신고 대상 수 (10분 캐시)
		$check = null;
		if (Config::isReady($config))
		{
			try
			{
				$r = (new Sheet($config))->reportTargets(date('Ym'), Context::get('refresh') === 'Y');
				$check = ['ok' => true, 'text' => date('n') . '월 신고 대상 ' . count($r['rows']) . '곳 (사업자번호 있는 행 ' . $r['total'] . '개), 읽은 시각 ' . date('m-d H:i', $r['fetched'])];
			}
			catch (\Exception $e)
			{
				$check = ['ok' => false, 'text' => $e->getMessage()];
			}
		}

		Context::set('config', $config);
		Context::set('sheet_check', $check);
		Context::set('key_readable', $config->key_path !== '' && is_readable($config->key_path));
		Context::set('key_in_db', $config->key_enc !== '');
		Context::set('key_inside', $config->key_path !== '' && Config::keyInsideWebRoot($config->key_path));
		Context::set('instances', $output->toBool() ? ($output->data ?: []) : []);
		Context::set('zip_ok', Xlsx::isAvailable());
		Context::set('curl_ok', function_exists('curl_init') && function_exists('openssl_sign'));
		Context::set('protected_ok', Job::isProtected());
		Context::set('job_count', Job::countJobs());
		$kh = Job::keepHours();
		Context::set('keep_hours', $kh >= 24 && $kh % 24 === 0 ? ($kh / 24) . '일' : $kh . '시간');
		Context::set('storage_path', 'files/moonster_payroll/');
		Context::set('base_dir', \RX_BASEDIR);

		$this->setTemplatePath($this->module_path . 'views/admin/');
		$this->setTemplateFile('index');
	}

	public function procMoonster_payrollAdminSaveConfig()
	{
		$config = Config::get();
		$in = (array)Context::getRequestVars();
		$in['key_path'] = (string)Context::get('key_path'); // 빈칸으로 지울 때도 반영
		if ($error = Config::applyForm($config, $in, $_FILES['key_file'] ?? null))
		{
			return new \BaseObject(-1, $error);
		}
		$output = Config::save($config);
		if (!$output->toBool())
		{
			return $output;
		}
		// 설정을 바꾸면 캐시 지움
		foreach (glob(Sheet::cacheDir() . '*.json') ?: [] as $f)
		{
			@unlink($f);
		}
		$this->setMessage(lang('moonster_payroll.moonster_payroll_msg_config_saved'));
		$this->setRedirectUrl(getNotEncodedUrl('', 'module', 'admin', 'act', 'dispMoonster_payrollAdminIndex'));
	}
}
