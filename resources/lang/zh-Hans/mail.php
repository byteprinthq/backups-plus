<?php

return [
    'server_subject' => ':name 的备份失败',
    'server_text' => '最近 :count 次尝试均失败。上次成功备份：:last (UTC)。',
    'place_subject' => ':name 中的备份有问题',
    'place_text' => '存储 :name 未通过定期检查。请在需要备份之前尽快查看。',
    'reason' => '原因：:reason',
    'open' => '打开备份',
    'copy_subject' => ':name 的第二份副本失败',
    'copy_text' => '最近 :count 个备份未完整保存到第二存储。第一存储中有它们。',
];
