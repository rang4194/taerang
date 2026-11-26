<?php
class moonster_wehagoView extends moonster_wehago
{
    public function dispMoonster_wehagoContent()
    {
        $member = Context::get('logged_info');
        Context::set('moon_wehago_can_query', ($member->is_admin ?? '') === 'Y');
        $result = $_SESSION['moonster_wehago_result'] ?? '';
        unset($_SESSION['moonster_wehago_result']);
        Context::set('moon_wehago_result', htmlspecialchars($result, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
        $this->setLayoutPath($this->module_path . 'tpl/');
        $this->setLayoutFile('site_layout');
        $this->setTemplatePath($this->module_path . 'tpl/');
        $this->setTemplateFile('index');
    }
}