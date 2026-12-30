# 棚卸し PoC

入荷分ごとに製品ラベルを撮影し、Tesseract.jsまたはLLMで読み取ったシリアル番号をMySQLに登録します。

## 使い方

1. XAMPPのApacheとMySQLが起動している状態で <http://localhost/inventory_taking/public/> を開き、登録したログインIDとパスワードでログインします。所属会社の入荷一覧が表示されます。
2. 入荷名を入力し、読取方式を選択して入荷を開始します。初期値はTesseract.jsです。入荷時に選んだ方式を再認識にも使います。「連続撮影を開始」か「画像を選ぶ」から１台につき１枚送ります。画像はJPEG、PNG、WebPに対応しています。
3. 写真を送ると認識待ちになり、毎分のスケジューラ起動時にキューの処理が始まります。「保存済み」に反映されるまで撮影ページを開いておいてください。
4. 認識候補を写真と照合して登録します。番号の手入力、再認識、撮り直しのための写真削除もできます。認識にかかった時間は結果の右側に表示されます。
5. 写真が１枚以上あり、保存済みの写真すべてのシリアル番号が登録されると、Excel（.xlsx）またはCSVを出力できます。Excel出力では、先頭のゼロや長い番号を保持するためにシリアル番号を文字列で保存します。CSVをExcelで開く場合は「データ」から取り込み、シリアル番号列を文字列に指定してください。

パスワードは画面上部の「パスワード変更」から変更できます。変更後、同じアカウントで使っていたほかの端末やブラウザーでは再ログインが必要です。

スマホからは、PC側でHTTPSを設定したうえで、同じネットワークから `https://PCのLAN内IP/inventory_taking/public/` を開きます。Web画面内の連続撮影にはスマホが信頼するHTTPS接続とカメラ許可が必要です。PCのlocalhostでもカメラ許可が必要です。

## 会社とログインユーザーの登録

データベースをマイグレーションしたあと、運用担当者がプロジェクトフォルダーで会社とユーザーを登録します。

```sh
php artisan inventory:company-add example "株式会社サンプル"
php artisan inventory:user-add example sample-user "担当者名"
```

最初の引数は会社コードで、2番目は全社で一意のログインIDです。ログインIDは半角英数字、ハイフン、アンダースコアを使い、英数字で始まる50文字以内で指定します。大文字と小文字は区別しません。ユーザー登録時は、パスワードを端末の非表示プロンプトで2回入力します。

メールアドレスでのログインから切り替える場合は、`php artisan migrate` を実行します。既存ユーザーのログインIDは `user-<usersテーブルのid>` です。例えば `id` が `1` のユーザーは、ログインID `user-1` と従来のパスワードを使用します。

Basic認証から移行する場合は、`php artisan migrate` で既存の入荷と写真を「既存データ」会社（会社コード `legacy`）に引き継ぎます。既存の入荷を取り扱う担当者は、`inventory:user-add` の会社コードに `legacy` を指定して登録してください。切り替え後は登録したアカウントでログインします。

## cronと設定

さくらのレンタルサーバーでは、[サーバーコントロールパネルのCRON設定](https://help.sakura.ad.jp/rs/2242/)で、以下のコマンドを毎分実行するよう登録します。PHPと `artisan` のパスは設置先に合わせてください。

```sh
/usr/local/bin/php /home/アカウント名/www/inventory/artisan schedule:run
```

処理中に追加されたジョブも続けて処理し、キューが空になったら終了します。前回の処理が実行中なら次の起動はスキップします。キューと重複防止に使用するキャッシュは、既定の `QUEUE_CONNECTION=database` と `CACHE_STORE=database` を使います。切り替え時は既存の常駐ワーカーを停止してください。

Windowsでローカル開発するときは、`composer dev` に含まれる `php artisan schedule:work` が毎分スケジューラを起動します。XAMPPでスケジューラだけを起動する場合は、プロジェクトフォルダーで `C:\xampp_824\php\php.exe artisan schedule:work` を実行します。Codex App Serverを使う場合は、Codex CLIでChatGPTにサインインしたWindowsユーザーで起動してください。

`.env` の `INVENTORY_AUTO_REGISTER` は初期値が `false` です。実物ラベルで精度を確認して `true` に変更すると、明確に読めた番号を自動登録し、判別できなかった画像や重複を要確認に回します。

Tesseract.jsはサーバーのNode.jsで英語と日本語の学習データを読み込み、保存した写真をローカルで処理します。シリアル番号の見出しと値を読み取れるよう、ラベルを大きく撮影してください。番号だけを撮影した場合は候補を要確認にします。

候補を特定できない場合は、文字配置の設定を変えて最大3通りで読み取り直します。それでも候補がなく、文字を取得できている場合だけ、その文字列をLLMに渡して候補を選びます。LLMの返す番号はOCR結果に含まれる文字列であることを検証します。LLMの接続先とモデルには以下の既存設定を使います。OpenAI APIを選んでいる場合、この補助判断にAPI料金が発生します。

LLMを選んだ場合の既定の認識経路は `INVENTORY_AI_PROVIDER=codex_app_server` です。`INVENTORY_CODEX_MODEL` が空欄の場合、サインイン中のCodexの既定モデルを使用します。

OpenAI APIを使う場合は `.env` に以下を設定し、`OPENAI_API_KEY` に発行したキーを入力します。`INVENTORY_OPENAI_MODEL` には画像入力とStructured Outputsに対応するモデルを指定してください。既定は `gpt-6.1-terra` です。

```dotenv
INVENTORY_AI_PROVIDER=openai_api
OPENAI_API_KEY=
INVENTORY_OPENAI_MODEL=gpt-6.1-terra
```

画像はサーバーの非公開ストレージに保存します。設定を変更したら、設定キャッシュを使っている場合は `php artisan config:cache` で更新してください。

## 新しい環境での構築

PHP 8.2以上、Composer、MySQL、Node.js 22、npmを用意します。Codex App Serverを使う場合はCodex CLIも用意します。Composerの依存関係をインストールし、`.env.example` を `.env` にコピーします。MySQLに専用データベースを作って接続を設定後、`php artisan key:generate` と `php artisan migrate` を実行します。「会社とログインユーザーの登録」の手順で初回アカウントを登録します。Apacheは `public` をアプリの公開ディレクトリとして扱います。

サーバーで `npm ci --omit=dev` を実行し、Tesseract.jsと学習データをインストールします。キューの実行環境から `node` が見つからない場合は、`INVENTORY_NODE` にNode.jsの実行ファイルの絶対パスを指定してください。既存環境の更新時もnpmの依存関係をインストールし、`php artisan migrate` を実行してください。既存の入荷にはLLMが設定されます。
