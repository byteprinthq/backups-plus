<?php

return [
    'backup_failed' => '服务器备份失败',
    'backup_failed_text' => ':server 最近 :count 次备份未成功。原因：:reason 最近一次完好的备份：:last。',
    'backup_incomplete' => '备份不完整',
    'backup_incomplete_text' => ':server 最近 :count 次备份不完好。最新的备份缺少文件或数据库，页面上会列出。最近一次完好的备份：:last。',
    'backup_late' => '多日没有完好的备份',
    'backup_late_text' => ':server 已多日没有完好的备份。最近一次完好的备份：:last。',
    'restore_done' => '备份已恢复',
    'restore_done_text' => ':date 的备份已恢复到 :server。',
    'restore_failed' => '恢复备份失败',
    'restore_failed_text' => ':date 的备份无法恢复到 :server。原因：:reason 启动服务器前请先打开页面查看。',
    'backup_done' => '备份已完成',
    'backup_done_text' => ':server 的一次备份已完成。',
    'storage_failed' => '存储出现问题',
    'storage_failed_text' => '无法访问 :storage 中的备份，或备份未通过检查。原因：:reason',
    'copy_failed' => '第二份副本失败',
    'copy_failed_text' => ':server 最近 :count 次备份未能完整存入第二存储。第一存储中有这些备份。原因：:reason',
    'no_good_one' => '暂无',
];
