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

## কিছু নিয়ম

- কাস্টমার শেষ মেসেজ দেওয়ার পর **২৪ ঘণ্টা** পর্যন্ত যেকোনো মেসেজ পাঠানো যায়। তারপর শুধু approved টেমপ্লেট পাঠানো যায়। অ্যাপ এটা নিজেই আটকায়।
- টোকেন আর secret ডেটাবেসে এনক্রিপ্ট করে রাখা হয়। কোনো লগে লেখা হয় না।
- Graph API ভার্সন বদলাতে হলে `inc/whatsapp.php`-এ `WA_GRAPH_VERSION` লাইনটা বদলান।
