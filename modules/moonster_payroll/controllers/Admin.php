<?php

namespace Rhymix\Modules\Moonster_Payroll\Controllers;

use Context;
use Rhymix\Modules\Moonster_Payroll\Models\Config;
use Rhymix\Modules\Moonster_Payroll\Models\Job;
use Rhymix\Modules\Moonster_Payroll\Models\Sheet;
use Rhymix\Modules\Moonster_Payroll\Models\Xlsx;

/**
 * 관리자: 구글 시트 설정(주소·탭) + 페이지 목록 + 서버 점검 + 남은 작업 파일 지우기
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

		Context::set('config', $config);
		Context::set('instances', $output->toBool() ? ($output->data ?: []) : []);
		Context::set('zip_ok', Xlsx::isAvailable());
		Context::set('curl_ok', function_exists('curl_init'));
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
		if ($error = Config::applyForm($config, (array)Context::getRequestVars()))
		{
			return new \BaseObject(-1, $error);
		}
		$output = Config::save($config);
		if (!$output->toBool())
		{
			return $output;
		}
		// 설정을 바꾸면 시트 보관본 지움 (다음 ⟳ 때 새로 불러옴)
		Sheet::clearCache();
		$this->setMessage(lang('moonster_payroll.moonster_payroll_msg_config_saved'));
		$this->setRedirectUrl(getNotEncodedUrl('', 'module', 'admin', 'act', 'dispMoonster_payrollAdminIndex'));
	}
}
