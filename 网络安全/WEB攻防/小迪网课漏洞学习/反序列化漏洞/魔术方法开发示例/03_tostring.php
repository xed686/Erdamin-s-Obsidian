<?php
/**
 * __toString() 开发示例：值对象（Value Object）的"字符串外观"
 * 运行：php 03_tostring.php
 *
 * ===== 给 PHP 新手的前置说明 =====
 * 值对象：只关心"值"的小类，比如金额、URL；用对象是为了把校验和格式集中写在一处
 * echo / 字符串拼接 / printf 遇到对象时，如果类里写了 __toString()，
 *   PHP 会自动调它，把返回的字符串当成这个对象的样子
 * 没写 __toString() 的话，把对象当字符串用会直接报错：
 *   Object of class Money could not be converted to string
 */

class Money
{
    // 用"分"存整数，避免 0.1 + 0.2 出现 0.30000000000000004 这种浮点误差
    private $cents;
    private $currency;   // 币种，字符串

    public function __construct($cents, $currency = 'CNY')
    {
        // (int) 是强制类型转换：把传进来的值转成整数，防止有人传字符串或小数
        $this->cents = (int)$cents;
        $this->currency = $currency;
    }

    /**
     * 两个金额相加：返回一个新的 Money 对象（不修改原对象）
     * Money $other 是"类型声明"：要求传入的参数必须是 Money 对象，否则报错
     */
    public function add(Money $other)
    {
        // 1299 分 + 500 分 = 1799 分；两个"分"直接相加，就是安全做法
        return new Money($this->cents + $other->cents, $this->currency);
    }

    /**
     * __toString()：把对象当字符串用时自动调用
     * 规则：必须 return 一个 string，不能 echo，也不能返回数字/数组
     */
    public function __toString()
    {
        // 三元表达式：币种是 CNY 就显示 ¥，否则显示 $（只做演示，真实项目要处理更多币种）
        // number_format(数值, 小数位数)：把 1299 / 100 = 12.99 格式化成 "12.99"
        return ($this->currency === 'CNY' ? '¥' : '$') . number_format($this->cents / 100, 2);
        // === 是"严格比较"：值和类型都要一样；== 只比较转换后的值，如 '0' == 0 为真
    }
}

$price = new Money(1299);   // 12.99 元
$fee   = new Money(500);    // 5.00 元
$total = $price->add($fee); // 17.99 元

echo "1) 字符串拼接: " . $price . PHP_EOL;        // . 的右边是对象 -> 自动调 __toString()
echo "2) 双引号内插值: {$fee}\n";                // {$fee} 插值时同样自动调 __toString()
printf("3) printf 当字符串用: %s\n", $total);    // printf 要求 %s 处是字符串 -> 自动调 __toString()
echo "4) 强制转字符串取长度: " . strlen((string)$total) . PHP_EOL;
// (string)$total：显式把对象转成字符串，同样走 __toString()
// strlen()：取字符串长度；"¥17.99" 里 ¥ 在 UTF-8 中占 3 字节，所以输出 7 而不是 5
