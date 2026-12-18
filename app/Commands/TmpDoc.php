<?php
namespace App\Commands;
class TmpDoc extends \CodeIgniter\CLI\BaseCommand { protected $group='tmp'; protected $name='tmp:doc';
 public function run(array $p){ $md=file_get_contents($p[1]); $d=\App\Libraries\DocumentService::generate($p[0],$md,'Uji'); $src=config(\Config\ChatAI::class)->documentPath.'/'.$d['stored_name']; copy($src,$p[2]); unlink($src); echo json_encode($d),"\n"; } }
