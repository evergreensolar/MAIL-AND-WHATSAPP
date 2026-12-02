# WhatsApp সেটআপ (Meta Cloud API)

এই গাইড Phase 1-এর জন্য: নম্বর যুক্ত করা, webhook চালু করা, আর মেসেজ পাঠানো ও পাওয়া। Flows, Inbox আর Bot-এর ধাপগুলো পরের Phase-এ এখানে যোগ হবে।

## ১. Permanent access token (System User)

1. [business.facebook.com](https://business.facebook.com) → **Settings → Users → System users → Add** খুলুন। নাম দিন, রোল দিন **Admin**।
2. ওই System User-এ **Assign assets** চাপুন:
   - আপনার Meta App, **Full control** দিয়ে
   - আপনার WhatsApp Account, **Full control** দিয়ে
3. **Generate new token** চাপুন। App বাছুন, Expiry দিন **Never**।
4. Permission-এ টিক দিন:
   - `whatsapp_business_messaging`
   - `whatsapp_business_management`
5. টোকেনটা কপি করে রাখুন। এটা একবারই দেখায়।

## ২. প্রয়োজনীয় ID আর secret

- **Phone Number ID** আর **WhatsApp Business Account ID (WABA ID):** Meta App dashboard → **WhatsApp → API Setup** পেজে পাবেন।
- **App secret:** Meta App dashboard → **App settings → Basic → App secret → Show**।

## ৩. অ্যাপে নম্বর যোগ করুন

1. Admin → **WhatsApp** → **Add number** খুলে ঘরগুলো পূরণ করুন।
2. নম্বরের পেজ খুলে **Test connection** চাপুন। নম্বরের নাম, quality rating আর messaging limit দেখালে বুঝবেন কানেকশন ঠিক আছে।
3. **Subscribe app to WABA** চাপুন। এটা না করলে webhook আসবে না।

## ৪. Webhook

1. Meta App dashboard → **WhatsApp → Configuration → Webhook → Edit** খুলুন।
2. অ্যাপের নম্বর পেজে যে **Callback URL** আর **Verify token** দেখায়, সেগুলো এখানে বসিয়ে **Verify and save** চাপুন।
3. **Webhook fields → messages → Subscribe** চাপুন।

## ৫. Cron job (জরুরি)

cPanel → **Cron Jobs** → **Once Per Minute** বাছুন, তারপর এই কমান্ড দিন:

```
/usr/local/bin/php /home/CPANELUSER/inbox.yourcompany.com/cron.php
```

Webhook আসা প্রতিটা মেসেজ প্রথমে একটা টেবিলে জমা হয়। বেশিরভাগ হোস্টিংয়ে সঙ্গে সঙ্গেই প্রসেস হয়ে যায়। না হলে এই cron এক মিনিটের মধ্যে প্রসেস করে। কোনো মেসেজ ৫ বার চেষ্টার পরও প্রসেস না হলে Admin → WhatsApp পেজে **Failed** হিসেবে দেখায়।

## ৬. পরীক্ষা করুন

1. **Sync templates** চাপুন।
2. নম্বর পেজের **Send a test message** থেকে নিজের ফোনে `hello_world` টেমপ্লেট পাঠান।
3. ফোন থেকে উত্তর দিন। **Recent messages**-এ মেসেজটা দেখাবে।
4. এখন ২৪ ঘণ্টার মধ্যে সাধারণ টেক্সটও পাঠানো যাবে।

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
