<?php
/**
 * Birthday greeting for Anna Nikolaevna Shulz (born 29.02.1978) and other people.
 *
 * PHP 5.6 + Yii 1.1
 *
 * Минималистичная структура: один контроллер BirthdayGreetingController,
 * остальное — либо вызывается (BirthdayCalendar, GreetingComposer),
 * либо внедряется через DI (NewsProviderInterface, GreetingSenderInterface).
 * Журнал «уже поздравлено» — нативный кэш Yii: Yii::app()->cache.
 *
 * Запуск:
 *   export YII_PATH=/usr/share/php/yii/framework/yii.php
 *   export MAIL_FROM=crm@company.ru MAIL_FROM_NAME="CRM System"
 *   export NEWS_API_URL=https://news.example.com/api/hot
 *   export MAIL_RECIPIENT=shulc@company.ru
 *   php birthday_greeting.php
 *
 * Стандарт кода: PSR-2 (правила — phpcs.xml.dist; исключения — формат задания
 * «всё в одном файле»: несколько классов + side effects в bootstrap).
 */

/**
 * Возвращает значение переменной окружения или значение по умолчанию.
 *
 * Секреты в коде не хранятся — всё читается из окружения.
 *
 * @param string $key     имя переменной окружения
 * @param mixed  $default значение по умолчанию, если переменная не задана
 *
 * @return mixed
 */
function env($key, $default = null)
{
    $value = getenv($key);

    return (false === $value || '' === $value) ? $default : $value;
}

// ---------------------------------------------------------------------------
// Зависимости, внедряемые в контроллер (DI)
// ---------------------------------------------------------------------------

/**
 * Зависимость контроллера (DI): источник «горячей новости дня».
 */
interface NewsProviderInterface
{
    /**
     * Возвращает текст горячей новости дня.
     *
     * @return string
     *
     * @throws RuntimeException при ошибке запроса или некорректном ответе API
     */
    public function fetchHotNews();
}

/**
 * Источник новости по HTTP: ожидает JSON вида {"text": "..."}.
 */
class HttpNewsProvider implements NewsProviderInterface
{
    /** @var string URL новостного API */
    private $endpoint;

    /**
     * Конструктор.
     *
     * @param string $endpoint URL новостного API
     *
     * @throws RuntimeException если endpoint пуст
     */
    public function __construct($endpoint)
    {
        if ('' === (string) $endpoint) {
            throw new RuntimeException('Не задан NEWS_API_URL (новостное API)');
        }

        $this->endpoint = $endpoint;
    }

    /**
     * Забирает новость дня у API. Ответ валидируется: JSON-объект с полем text.
     *
     * @return string
     *
     * @throws RuntimeException при ошибке curl или некорректном payload
     */
    public function fetchHotNews()
    {
        $ch = curl_init($this->endpoint);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 5);
        $raw = curl_exec($ch);
        $error = curl_error($ch);
        curl_close($ch);

        if (false === $raw) {
            throw new RuntimeException('News API request failed: ' . $error);
        }

        $data = json_decode($raw, true);
        if (!is_array($data) || !isset($data['text'])) {
            throw new RuntimeException('News API returned an unexpected payload');
        }

        return $data['text'];
    }
}

/**
 * Зависимость контроллера (DI): транспорт отправки поздравлений.
 */
interface GreetingSenderInterface
{
    /**
     * Отправляет письмо получателю.
     *
     * @param string $recipientEmail e-mail получателя
     * @param string $subject        тема письма
     * @param string $body           тело письма (text/plain)
     *
     * @return bool успех отправки
     */
    public function send($recipientEmail, $subject, $body);
}

/**
 * Транспорт отправки через нативный компонент Yii mailer (расширение yii-mail).
 */
class YiiMailGreetingSender implements GreetingSenderInterface
{
    /** @var string адрес отправителя */
    private $fromEmail;

    /** @var string имя отправителя */
    private $fromName;

    /**
     * Конструктор.
     *
     * @param string $fromEmail адрес отправителя
     * @param string $fromName  имя отправителя
     *
     * @throws RuntimeException если адрес отправителя пуст
     */
    public function __construct($fromEmail, $fromName)
    {
        if ('' === (string) $fromEmail) {
            throw new RuntimeException('Не задан MAIL_FROM (адрес отправителя)');
        }

        $this->fromEmail = $fromEmail;
        $this->fromName = $fromName;
    }

    /**
     * Собирает YiiMailMessage и отправляет через Yii::app()->mailer.
     *
     * @param string $recipientEmail e-mail получателя
     * @param string $subject        тема письма
     * @param string $body           тело письма (text/plain)
     *
     * @return bool успех отправки
     */
    public function send($recipientEmail, $subject, $body)
    {
        $message = new YiiMailMessage();
        $message->setFrom(array($this->fromEmail => $this->fromName));
        $message->setTo($recipientEmail);
        $message->setSubject($subject);
        $message->setBody($body, 'text/plain');

        return (bool) Yii::app()->mailer->send($message);
    }
}

// ---------------------------------------------------------------------------
// Домен: вызывается контроллером
// ---------------------------------------------------------------------------

/**
 * Логика дат: сегодня ли день рождения, когда следующий.
 *
 * Месяц и день хранятся отдельно, потому что «склеить» 29.02 с произвольным
 * годом нельзя: new DateTime('1978-02-29') бросает Exception, а mktime
 * молча переполняет дату в 1978-03-01.
 */
class BirthdayCalendar
{
    /** @var int месяц рождения, 1..12 */
    private $month;

    /** @var int день рождения, 1..31 */
    private $day;

    /**
     * Создание только через фабрику fromBirthDate().
     *
     * @param int $month месяц рождения
     * @param int $day   день рождения
     *
     * @throws InvalidArgumentException если дата невозможна (например, 30.02)
     */
    private function __construct($month, $day)
    {
        $this->month = $month;
        $this->day = $day;

        // 2004 — високосный зонд: разрешает 29.02, отсекает 30.02 и прочее
        if (!checkdate($this->month, $this->day, 2004)) {
            throw new InvalidArgumentException(
                sprintf('Invalid birthday date: %02d-%02d', $this->month, $this->day)
            );
        }
    }

    /**
     * Фабрика из даты рождения в формате YYYY-MM-DD.
     *
     * @param string $birthDate дата рождения
     *
     * @return self
     *
     * @throws InvalidArgumentException если формат даты неверен
     */
    public static function fromBirthDate($birthDate)
    {
        $parts = explode('-', $birthDate);
        if (count($parts) !== 3) {
            throw new InvalidArgumentException('birth_date must match YYYY-MM-DD: ' . $birthDate);
        }

        return new self((int) $parts[1], (int) $parts[2]);
    }

    /**
     * Проверяет, сегодня ли день рождения.
     *
     * Особый случай 29.02: в високосный год праздник 29.02,
     * в невисокосный — переносится на 28.02.
     *
     * @param DateTime $today текущая дата
     *
     * @return bool
     */
    public function isBirthday(DateTime $today)
    {
        $monthDay = $today->format('m-d');

        if (!$this->isLeapDayBirthday()) {
            return $monthDay === $this->monthDay();
        }

        return $this->isLeapYear((int) $today->format('Y'))
            ? '02-29' === $monthDay
            : '02-28' === $monthDay;
    }

    /**
     * Возвращает ближайший день рождения (сегодня включительно).
     *
     * Празднование происходит раз в год, поэтому достаточно проверить
     * этот и следующий год.
     *
     * @param DateTime $today текущая дата
     *
     * @return DateTime дата ближайшего праздника
     */
    public function nextBirthday(DateTime $today)
    {
        $year = (int) $today->format('Y');

        $thisYear = $this->celebrationDateInYear($year);
        if ($thisYear >= $today) {
            return $thisYear;
        }

        return $this->celebrationDateInYear($year + 1);
    }

    /**
     * Дата праздника в конкретном году (для 29.02 — с учётом високосности).
     *
     * @param int $year год
     *
     * @return DateTime
     */
    private function celebrationDateInYear($year)
    {
        if (!$this->isLeapDayBirthday()) {
            return new DateTime(sprintf('%d-%s', $year, $this->monthDay()));
        }

        return new DateTime(
            sprintf('%d-02-%02d', $year, $this->isLeapYear($year) ? 29 : 28)
        );
    }

    /**
     * Родился ли именинник именно 29 февраля.
     *
     * @return bool
     */
    private function isLeapDayBirthday()
    {
        return 2 === $this->month && 29 === $this->day;
    }

    /**
     * Месяц-день в формате MM-DD для строкового сравнения.
     *
     * @return string
     */
    private function monthDay()
    {
        return sprintf('%02d-%02d', $this->month, $this->day);
    }

    /**
     * Високосный ли год (нативная проверка через checkdate).
     *
     * @param int $year год
     *
     * @return bool
     */
    private function isLeapYear($year)
    {
        return checkdate(2, 29, $year);
    }
}

/**
 * Сборка темы и тела письма.
 *
 * Тексты — через нативный перевод Yii::t() (плейсхолдеры {name} и т.п.),
 * даты — через нативный CDateFormatter: при 'language' => 'ru' в конфиге
 * получаем «26 ноября 2026», а не английские месяцы от date('d F Y').
 */
class GreetingComposer
{
    /** @var array валидированные данные именинника */
    private $person;

    /** @var string текст новости дня */
    private $newsText;

    /**
     * Конструктор.
     *
     * @param array  $person   данные именинника: name, birth_date, hometown, address[, gender]
     * @param string $newsText текст новости дня
     */
    public function __construct(array $person, $newsText)
    {
        $this->person = $person;
        $this->newsText = $newsText;
    }

    /**
     * Тема письма.
     *
     * @return string
     */
    public function subject()
    {
        return Yii::t('birthday', 'С днем рождения, {name}!', array(
            '{name}' => $this->person['name'],
        ));
    }

    /**
     * Тело письма: персональное поздравление + данные + новость дня.
     *
     * @return string
     */
    public function body()
    {
        return sprintf(
            "%s\n\n%s\n\n%s: %s",
            $this->birthdayNews(),
            Yii::t('birthday', '{name}, ур. {birth_date}. Город: {hometown}. Адрес: {address}.', array(
                '{name}' => $this->person['name'],
                '{birth_date}' => $this->person['birth_date'],
                '{hometown}' => $this->person['hometown'],
                '{address}' => $this->person['address'],
            )),
            Yii::t('birthday', 'Горячие новости дня'),
            $this->newsText
        );
    }

    /**
     * Персональная поздравительная строка с датой в русской локали.
     *
     * @return string
     */
    private function birthdayNews()
    {
        $verb = (isset($this->person['gender']) && 'f' === $this->person['gender'])
            ? Yii::t('birthday', 'родилась')
            : Yii::t('birthday', 'родился');

        return Yii::t('birthday', 'Сегодня, {date}, в г.{hometown} {verb} {name}!', array(
            '{date}' => Yii::app()->dateFormatter->format('d MMMM yyyy', time()),
            '{hometown}' => $this->person['hometown'],
            '{verb}' => $verb,
            '{name}' => $this->person['name'],
        ));
    }
}

// ---------------------------------------------------------------------------
// Единственный контроллер: зависимости внедрены через DI
// ---------------------------------------------------------------------------

/**
 * Контроллер поздравлений с днём рождения.
 *
 * Единственная точка входа домена: зависимости (новости, транспорт)
 * внедряются через конструктор (DI), журнал отправок — нативный кэш Yii.
 */
class BirthdayGreetingController extends CController
{
    /** @var NewsProviderInterface источник новости дня (DI) */
    private $newsProvider;

    /** @var GreetingSenderInterface транспорт отправки письма (DI) */
    private $greetingSender;

    /**
     * Конструктор. Точка сборки зависимостей — bootstrap в конце файла
     * либо код вызывающего приложения.
     *
     * @param string                       $id             id контроллера
     * @param CWebModule|null              $module         модуль (если есть)
     * @param NewsProviderInterface|null   $newsProvider   источник новости дня
     * @param GreetingSenderInterface|null $greetingSender транспорт отправки
     *
     * @throws RuntimeException если зависимости не внедрены
     */
    public function __construct(
        $id,
        $module = null,
        NewsProviderInterface $newsProvider = null,
        GreetingSenderInterface $greetingSender = null
    ) {
        parent::__construct($id, $module);

        if (null === $newsProvider || null === $greetingSender) {
            throw new RuntimeException('DI: контроллеру нужны NewsProviderInterface и GreetingSenderInterface');
        }

        $this->newsProvider = $newsProvider;
        $this->greetingSender = $greetingSender;
    }

    /**
     * Поздравляет одного именинника: проверяет дату, при совпадении
     * отправляет письмо. Если новость не передана — запрашивает у DI-провайдера.
     *
     * @param array       $person   name, birth_date, hometown, address, email[, gender]
     * @param string      $birthday дата рождения YYYY-MM-DD
     * @param string|null $hotNews  новость дня; null — запрос через NewsProviderInterface
     *
     * @return void
     *
     * @throws InvalidArgumentException если у $person нет обязательных полей
     */
    public function actionGreet(array $person, $birthday, $hotNews = null)
    {
        $this->assertPerson($person);

        if (!$this->isBirthdayToday($birthday)) {
            echo "Сегодня не день рождения: {$person['name']}\n";
            $nextBirthday = BirthdayCalendar::fromBirthDate($birthday)->nextBirthday(new DateTime());
            echo 'Следующий день рождения: '
                . Yii::app()->dateFormatter->format('dd.MM.yyyy', $nextBirthday->getTimestamp()) . "\n";
            return;
        }

        $this->sendGreeting($person, $hotNews);
    }

    /**
     * Поздравляет список именинников.
     *
     * Сначала отбираются сегодняшние именинники, затем новость дня
     * запрашивается один раз на всех (и только если именинники есть).
     *
     * @param array $people список именинников (поля как у $person в actionGreet)
     *
     * @return void
     *
     * @throws InvalidArgumentException если у кого-то нет обязательных полей
     */
    public function greetAll(array $people)
    {
        $todays = array();
        foreach ($people as $person) {
            $this->assertPerson($person);
            if ($this->isBirthdayToday($person['birth_date'])) {
                $todays[] = $person;
            }
        }

        if (array() === $todays) {
            echo "Сегодня именинников нет\n";
            return;
        }

        // Новость дня — один запрос на всех
        $hotNews = $this->fetchNews();
        if (false === $hotNews) {
            return;
        }

        foreach ($todays as $person) {
            $this->sendGreeting($person, $hotNews);
        }
    }

    /**
     * Отправляет поздравление сегодняшнему имениннику: антидубль,
     * сборка письма, отправка и отметка в журнале.
     * Общий путь для actionGreet() и greetAll() — проверка даты не повторяется.
     *
     * @param array       $person  данные именинника
     * @param string|null $hotNews готовая новость дня; null — запрос у провайдера
     *
     * @return void
     */
    private function sendGreeting(array $person, $hotNews = null)
    {
        if (null === $hotNews) {
            $hotNews = $this->fetchNews();
            if (false === $hotNews) {
                return;
            }
        }

        // Антидубль — нативный кэш Yii; маркер хранится бессрочно
        $key = 'birthday:sent:' . $person['email'] . ':' . date('Y-m-d');
        if (false !== Yii::app()->cache->get($key)) {
            echo "Именинник уже поздравлен сегодня: {$person['name']}\n";
            return;
        }

        $composer = new GreetingComposer($person, $hotNews);

        if (!$this->greetingSender->send($person['email'], $composer->subject(), $composer->body())) {
            Yii::log('Не удалось отправить поздравление: ' . $person['name'], CLogger::LEVEL_ERROR, 'birthday');
            echo "Не удалось отправить поздравление: {$person['name']}\n";
            return;
        }

        // add() атомарен: при гонке двух cron-нод второй маркер не перезапишет первый
        Yii::app()->cache->add($key, date('c'), 0);
        Yii::log('Письмо отправлено: ' . $person['name'], CLogger::LEVEL_INFO, 'birthday');
        echo "Письмо успешно отправлено имениннику: {$person['name']}\n";
    }

    /**
     * Забирает новость дня у внедрённого провайдера, обрабатывая ошибку.
     *
     * @return string|false текст новости или false при ошибке
     */
    private function fetchNews()
    {
        try {
            return $this->newsProvider->fetchHotNews();
        } catch (Exception $e) {
            Yii::log('Не удалось получить новость дня: ' . $e->getMessage(), CLogger::LEVEL_ERROR, 'birthday');
            echo "Не удалось получить новость дня: {$e->getMessage()}\n";
            return false;
        }
    }

    /**
     * Сегодня ли день рождения по дате рождения YYYY-MM-DD.
     *
     * @param string $birthDate дата рождения
     *
     * @return bool
     */
    private function isBirthdayToday($birthDate)
    {
        return BirthdayCalendar::fromBirthDate($birthDate)->isBirthday(new DateTime());
    }

    /**
     * Проверяет наличие обязательных полей именинника.
     *
     * @param array $person данные именинника
     *
     * @return void
     *
     * @throws InvalidArgumentException если отсутствует обязательное поле
     */
    private function assertPerson(array $person)
    {
        foreach (array('name', 'birth_date', 'hometown', 'address', 'email') as $field) {
            if (!isset($person[$field])) {
                throw new InvalidArgumentException(
                    sprintf('Поле "%s" обязательно для именинника', $field)
                );
            }
        }
    }
}

// ---------------------------------------------------------------------------
// Bootstrap: поднимаем консольное приложение Yii и вызываем контроллер
// ---------------------------------------------------------------------------
if (!class_exists('Yii', false)) {
    $yii = env('YII_PATH');
    if (null === $yii || !is_file($yii)) {
        fwrite(STDERR, "Укажите YII_PATH — путь к framework/yii.php\n");
        exit(1);
    }
    require_once $yii;
}

$runtime = __DIR__ . '/runtime'; // для CFileCache и логов Yii
if (!is_dir($runtime)) {
    @mkdir($runtime, 0775, true);
}

Yii::createConsoleApplication(array(
    'basePath' => __DIR__,
    'name' => 'Birthday Greeting',
    'sourceLanguage' => 'ru',
    'language' => 'ru', // DateFormatter: «26 ноября 2026», а не «26 November 2026»
    'import' => array(
        'application.extensions.yii-mail.*',
    ),
    'components' => array(
        'mailer' => array(
            'class' => 'ext.yii-mail.YiiMail',
            'transportType' => 'php',
            'logging' => true,
            'dryRun' => false,
        ),
        'cache' => array(
            'class' => 'CFileCache',
        ),
        // Куда пишут вызовы Yii::log(): runtime/logs/birthday.log
        'log' => array(
            'class' => 'CLogRouter',
            'routes' => array(
                array(
                    'class' => 'CFileLogRoute',
                    'logFile' => 'birthday.log',
                    'levels' => 'info, warning, error',
                ),
            ),
        ),
    ),
));

$recipient = env('MAIL_RECIPIENT', 'shulc@company.ru');

$people = array(
    array(
        'name' => 'Анна Николаевна Шульц',
        'birth_date' => '1978-02-29',
        'hometown' => 'Владивосток',
        'address' => 'г.Елизово, ул.Ленина д.2 кв.3',
        'email' => $recipient,
        'gender' => 'f',
    ),
    array(
        'name' => 'Иван Петрович Сидоров',
        'birth_date' => '1985-11-26',
        'hometown' => 'Москва',
        'address' => 'г.Москва, ул.Тверская д.1 кв.1',
        'email' => $recipient,
        'gender' => 'm',
    ),
);

$controller = new BirthdayGreetingController(
    'greet',
    null,
    new HttpNewsProvider(env('NEWS_API_URL', '')),      // DI: новости
    new YiiMailGreetingSender(env('MAIL_FROM', ''), env('MAIL_FROM_NAME', '')) // DI: транспорт
);

$controller->greetAll($people);
