<?php
class moonster_orcatestView extends moonster_orcatest
{
    public function dispMoonster_orcatestContent()
    {
        $this->setTemplatePath($this->module_path . 'tpl/');
        $member = Context::get('logged_info');
        if (($member->is_admin ?? '') !== 'Y') {
            $this->setTemplateFile('admin_required');
            return;
        }

        $this->setLayoutPath($this->module_path . 'tpl/');
        $this->setLayoutFile('site_layout');
        $result = $_SESSION['moonster_orcatest_result'] ?? '';
        unset($_SESSION['moonster_orcatest_result']);
        Context::set('orca_front', true);
        Context::set('orca_success', strpos($result, '연결 성공') === 0);
        Context::set('orca_result', htmlspecialchars($result, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
        $this->setTemplateFile('index');
    }
}