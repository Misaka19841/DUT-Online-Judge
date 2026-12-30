<?php
require_once __DIR__.'/../app/models/UOJLang.php';

function expectSame($actual, $expected) {
    if ($actual !== $expected) {
        throw new RuntimeException('Expected '.json_encode($expected).', got '.json_encode($actual));
    }
}

$active = UOJLang::getAvailableLanguages();
expectSame(array_values(preg_grep('/^Java/', array_keys($active))), ['Java11', 'Java21']);
foreach (['Java7', 'Java8', 'Java11', 'Java14', 'Java17', 'Java21'] as $code) {
    $label = 'Java '.substr($code, 4);
    expectSame(UOJLang::getLanguageDisplayName($code), $label);
    expectSame(UOJLang::getMatchedLanguages(strtolower($label)), [$code]);
    expectSame(in_array($code, UOJLang::getMatchedLanguages('java'), true), true);
    expectSame(UOJLang::getLanguagesCSSClass($code), 'sh_java');
    $runtime = $code === 'Java11' ? 'Java11' : 'Java21';
    $path = 'std'.substr($code, 4).'.java';
    expectSame(UOJLang::findSourceCode('std', '', fn($name) => $name === $path),
        ['path' => $path, 'lang' => $runtime]);
    expectSame(UOJLang::getRunTypeFromLanguage($code), strtolower($runtime));
}
expectSame(array_keys(UOJLang::getAvailableLanguages(['Java8'])), ['Java11', 'Java21']);
expectSame(array_keys(UOJLang::getAvailableLanguages(['Java17'])), ['Java21']);
expectSame(array_keys(UOJLang::getAvailableLanguages(['Java21'])), ['Java21']);
expectSame(array_keys(UOJLang::getAvailableLanguages(['C++17'])), ['C++17', 'C++20']);
echo "Java language checks passed\n";
