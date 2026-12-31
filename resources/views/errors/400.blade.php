@include('errors._layout', [
    'code' => '400',
    'heading' => 'リクエストを処理できませんでした',
    'description' => $exception->getMessage() ?: '前の画面に戻って、もう一度お試しください。',
])
