# WhatsApp সেটআপ (Meta Cloud API)

Meta থেকে শুধু **দুটো জিনিস** আনতে হবে: একটা permanent token আর App secret। Phone Number ID, WABA ID খোঁজা আর webhook বসানো অ্যাপ নিজেই করে।

## ১. Permanent access token (System User)

1. [business.facebook.com/settings](https://business.facebook.com/settings) → **Users → System users → Add** খুলুন। নাম দিন (যেমন `office-app`), রোল দিন **Admin**।
2. নতুন System User বাছুন → **Assign assets** চাপুন:
   - **Apps** → আপনার Meta App → **Full control**
   - **WhatsApp accounts** → আপনার WhatsApp Business Account → **Full control**
3. **Generate new token** চাপুন:
   - App: আপনার Meta App
   - Token expiration: **Never**
   - Permissions: `whatsapp_business_messaging` আর `whatsapp_business_management`
4. টোকেনটা (`EAA...` দিয়ে শুরু) কপি করে রাখুন। এটা একবারই দেখায়।

## ২. App secret

[developers.facebook.com/apps](https://developers.facebook.com/apps) → আপনার App → **App settings → Basic** → **App secret**-এর পাশে **Show** চাপুন (ফেসবুক পাসওয়ার্ড চাইবে) → কপি করুন।

এটা সেই App হতে হবে, যেটা টোকেন বানানোর সময় বেছেছিলেন।

## ৩. অ্যাপে Connect করুন

1. Admin → **WhatsApp** → **Connect WhatsApp**-এ টোকেন আর App secret বসিয়ে **Find my numbers** চাপুন।
2. আপনার WhatsApp নম্বরগুলোর তালিকা আসবে। যেটা চালাতে চান টিক দিয়ে **Connect selected** চাপুন।
3. অ্যাপ নিজেই তিনটে কাজ করবে:
   - নম্বর সেভ করবে
   - Meta-তে webhook-এর URL বসিয়ে `messages` subscribe করবে
   - টেমপ্লেট sync করবে
4. নম্বর খুলে **Test connection** চাপুন। নাম আর quality rating দেখালে সব ঠিক আছে।

**সাবধান:** Connect করলে ওই নম্বরের মেসেজ এই অ্যাপে আসতে শুরু করে। আগের কোনো সার্ভিস আর মেসেজ পাবে না।

মেসেজ আসা বন্ধ হলে নম্বর পেজে **Reconnect webhook** চাপুন।

## ৪. সমস্যা হলে

| এরর | মানে |
|---|---|
| token is not valid | টোকেন মুছে ফেলা হয়েছে বা ভুল কপি হয়েছে। ধাপ ১ আবার করুন। |
| App secret does not belong | অন্য App-এর secret দিয়েছেন। টোকেন যে App দিয়ে বানানো, সেটার secret দিন। |
| token has no WhatsApp account | ধাপ ১.২-এ WhatsApp account assign করা হয়নি, অথবা permission টিক দেওয়া হয়নি। |
| webhook ... error | সাইটটা https-এ খুলছে কিনা দেখুন। তারপর **Reconnect webhook** চাপুন। |

## ৫. Cron job (জরুরি)

**Hostinger:** hPanel → **Advanced → Cron Jobs** → **Custom** → প্রতি মিনিট (`* * * * *`) বাছুন, তারপর এই কমান্ড দিন:

```
/usr/bin/php /home/u660690445/domains/gentle-darkgreen-oryx-83.hostingersite.com/public_html/cron.php
```

পাথ মিলিয়ে নিন: hPanel → File Manager-এ `cron.php` যে ফোল্ডারে আছে।

**cPanel:** Cron Jobs → Once Per Minute → `/usr/local/bin/php /home/CPANELUSER/your-folder/cron.php`

Webhook আসা প্রতিটা মেসেজ প্রথমে একটা টেবিলে জমা হয়। বেশিরভাগ হোস্টিংয়ে সঙ্গে সঙ্গেই প্রসেস হয়ে যায়। না হলে এই cron এক মিনিটের মধ্যে প্রসেস করে। কোনো মেসেজ ৫ বার চেষ্টার পরও প্রসেস না হলে Admin → WhatsApp পেজে **Failed** হিসেবে দেখায়।

## ৬. পরীক্ষা করুন

1. নম্বর পেজের **Send a test message** থেকে নিজের ফোনে `hello_world` টেমপ্লেট পাঠান।
2. ফোন থেকে উত্তর দিন। **Recent messages**-এ মেসেজটা দেখাবে।
3. এখন ২৪ ঘণ্টার মধ্যে সাধারণ টেক্সটও পাঠানো যাবে।

## ৭. সোলার লিড বট চালু করুন

Admin → WhatsApp → নম্বর খুলে **Lead bot & leads** চাপুন।

1. **Step 1: Create the form in Meta** চাপুন। অ্যাপ নিজেই Meta-তে ফর্ম তৈরি করে publish করবে, আর Flow ID সেভ করে রাখবে।
   - Meta কোনো সমস্যা জানালে লাল রঙে দেখাবে। তখন ফর্মটা draft হিসেবে থেকে যায়।
   - সেই অবস্থায় টেস্ট করতে **Send as draft** টিক দিন।
2. **ERP**-এর জায়গায় তিনটে জিনিস দিন:
   - API URL
   - API key লাগলে header, যেমন `Authorization: Bearer ...`
   - ERP-এর উত্তরে ইনকোয়ারি নম্বরটা কোথায় থাকে (যেমন `inquiry_no` বা `data.enquiry_id`)
3. ERP কোন নামে ফিল্ড চায়, সেই অনুযায়ী **JSON body** বদলান। `{{name}}`-এর মতো জায়গায় অ্যাপ কাস্টমারের দেওয়া তথ্য বসিয়ে দেয়।
4. **Test ERP connection** চাপুন। ইনকোয়ারি নম্বর ফেরত এলে বুঝবেন সব ঠিক আছে।
5. **Bot ON** টিক দিয়ে **Save** চাপুন।
6. নিজের ফোন থেকে "hi" লিখে পুরোটা একবার চালিয়ে দেখুন।

ERP সাময়িক বন্ধ থাকলেও কাস্টমার ধন্যবাদ মেসেজ পায়, আর লিড সেভ থাকে। cron প্রতি ১০ মিনিটে ৫ বার পর্যন্ত আবার ERP-তে পাঠানোর চেষ্টা করে। নম্বর পাওয়া গেলে কাস্টমারকে পাঠিয়ে দেয়। Leads তালিকায় **Retry now** দিয়ে হাতেও আবার পাঠানো যায়। **Download CSV** দিয়ে সব লিড Excel-এ খোলা যায়।

## কিছু নিয়ম

- কাস্টমার শেষ মেসেজ দেওয়ার পর **২৪ ঘণ্টা** পর্যন্ত যেকোনো মেসেজ পাঠানো যায়। তারপর শুধু approved টেমপ্লেট পাঠানো যায়। অ্যাপ এটা নিজেই আটকায়।
- টোকেন আর secret ডেটাবেসে এনক্রিপ্ট করে রাখা হয়। কোনো লগে লেখা হয় না।
- Graph API ভার্সন বদলাতে হলে `inc/whatsapp.php`-এ `WA_GRAPH_VERSION` লাইনটা বদলান।
