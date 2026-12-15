<?php

declare(strict_types=1);

namespace Mirasai\Component\Mirasai\Administrator\Controller;

use Joomla\CMS\MVC\Controller\BaseController;

class DisplayController extends BaseController
{
    protected $default_view = 'dashboard';

    public function choices(): void
    {
        if (!$this->app->getIdentity()->authorise('core.admin') || !\Joomla\CMS\Session\Session::checkToken('post')) {
            throw new \RuntimeException('Forbidden', 403);
        }
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(\Mirasai\Library\Mcp\ClientStore::choices(
            $this->input->post->getCmd('access_lookup'), $this->input->post->getString('q', '')
        ), JSON_THROW_ON_ERROR);
        $this->app->close();
    }
}
